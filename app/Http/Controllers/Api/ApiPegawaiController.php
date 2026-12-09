<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\PejabatTtdController;
use App\Services\OneSignalService;
use App\Services\TurnstileService;
use App\Support\PgArrayHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ApiPegawaiController extends Controller
{
    /**
     * Ambil data pegawai aktif berdasarkan identitas terautentikasi (JWT Token).
     * Mencegah IDOR: Pegawai biasa HANYA dapat mengakses datanya sendiri.
     * Pejabat berwenang (SDM, Keuangan, Direksi, KSPI, Kadiv) dapat melihat pegawai yang diminta.
     */
    protected function getPegawaiByRequest(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return null;
        }

        $requestedNik = $request->query('nik') ?? $request->header('X-NIK');
        $requestedId = $request->query('pegawai_id') ?? $request->query('id') ?? $request->header('X-Pegawai-Id');

        // Jika tidak meminta NIK/ID spesifik atau target sama dengan akun sendiri
        $isSelfNik = empty($requestedNik) || (string) $requestedNik === (string) $authUser->nik;
        $isSelfId = empty($requestedId) || (string) $requestedId === (string) $authUser->id;

        if ($isSelfNik && $isSelfId) {
            return $authUser;
        }

        // Cek hak akses role untuk melihat pegawai lain
        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower($authUser->role ?? '');
        $isPrivileged = in_array($userLevel, ['1', '2', '7']) || in_array($dbRole, ['sdm', 'admin', 'keuangan', 'direktur', 'kspi', 'kadiv', 'tpdpk']);

        if (! $isPrivileged) {
            // Pegawai biasa dilarang intip data pegawai lain (Return false untuk 403 Forbidden)
            return false;
        }

        // Pejabat berwenang: ambil target yang diminta
        if ($requestedNik && (string) $requestedNik !== (string) $authUser->nik) {
            $target = Cache::remember("pegawai_nik_{$requestedNik}", 180, function () use ($requestedNik) {
                return DB::table('pegawai')->where('nik', $requestedNik)->first();
            });
            if ($target) {
                return $target;
            }
        }

        if ($requestedId && (string) $requestedId !== (string) $authUser->id) {
            $target = Cache::remember("pegawai_id_{$requestedId}", 180, function () use ($requestedId) {
                return DB::table('pegawai')->where('id', $requestedId)->first();
            });
            if ($target) {
                return $target;
            }
        }

        return $authUser;
    }

    /**
     * Helper otorisasi: cegah IDOR pada pemanggilan getPegawaiByRequest
     */
    protected function checkPegawaiAccess($pegawai)
    {
        if ($pegawai === false) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang mengakses data pegawai lain.',
            ], 403);
        }

        if (! $pegawai) {
            return response()->json([
                'success' => false,
                'message' => 'Data pegawai tidak ditemukan.',
            ], 404);
        }

        return null;
    }

    /**
     * Auth - Login Pegawai (Mobile App Flutter)
     */
    public function login(Request $request)
    {
        $request->validate([
            'nik' => 'required',
            'password' => 'required|string',
        ]);

        $nik = (string) trim($request->nik);
        $lockKey = 'login_fail_' . sha1($nik . '|' . $request->ip());
        if ((int) Cache::get($lockKey, 0) >= 5) {
            return response()->json([
                'success' => false,
                'message' => 'Terlalu banyak percobaan login gagal. Silakan coba lagi dalam 5 menit.',
            ], 429);
        }

        // Validasi Cloudflare Turnstile (wajib di production jika TURNSTILE_SECRET_KEY diset, atau bila token dikirim)
        $turnstileSecret = config('services.turnstile.secret_key');
        $turnstileToken = $request->input('captcha_token') ?? $request->input('cf-turnstile-response');
        if (! empty($turnstileSecret) && (app()->environment('production') || ! empty($turnstileToken))) {
            $turnstileResult = TurnstileService::verify(
                is_string($turnstileToken) ? $turnstileToken : null,
                $request->ip()
            );
            if (! ($turnstileResult['success'] ?? false)) {
                return response()->json([
                    'success' => false,
                    'message' => $turnstileResult['message'] ?? 'Verifikasi Cloudflare Turnstile tidak valid.',
                ], 422);
            }
        }

        $pegawai = DB::table('pegawai')->where('nik', $nik)->first();

        if (! $pegawai) {
            Cache::put($lockKey, (int) Cache::get($lockKey, 0) + 1, now()->addMinutes(5));
            return response()->json([
                'success' => false,
                'message' => 'NIK tidak terdaftar dalam database.',
            ], 401);
        }

        // Verifikasi Password terhadap kolom password di tabel pegawai lokal PostgreSQL
        $passwordValid = false;
        if (! empty($pegawai->password)) {
            if (password_verify($request->password, $pegawai->password)) {
                $passwordValid = true;
            }
        }
        // Fallback pra-produksi: HANYA aktif pada environment local development
        if (! $passwordValid && app()->environment('local')) {
            if ($request->password === (string) $pegawai->nik || $request->password === 'password') {
                $passwordValid = true;
                try {
                    DB::table('pegawai')->where('id', $pegawai->id)->update([
                        'password' => password_hash($request->password, PASSWORD_BCRYPT),
                    ]);
                } catch (\Throwable $e) {}
            }
        }

        if (! $passwordValid) {
            Cache::put($lockKey, (int) Cache::get($lockKey, 0) + 1, now()->addMinutes(5));
            return response()->json([
                'success' => false,
                'message' => 'Kata sandi salah atau akun belum dikonfigurasi password.',
            ], 401);
        }

        Cache::forget($lockKey);

        // Tentukan Role & Userlevel berdasarkan role/jabatan di database
        $roleKode = 'PEGAWAI';
        $userLevel = '5';
        $dbRole = strtolower($pegawai->role ?? '');
        $jabatanLower = strtolower($pegawai->jabatan ?? '');
        $divisiKadiv = $pegawai->divisi_kadiv ?? null;

        if ($dbRole === 'direktur' || str_contains($jabatanLower, 'direktur utama')) {
            $roleKode = 'DIRUT';
            $userLevel = '7';
        } elseif ($dbRole === 'admin' || $dbRole === 'sdm' || str_contains($jabatanLower, 'sdm') || $jabatanLower === 'admin' || $jabatanLower === 'administrator') {
            $roleKode = 'SDM';
            $userLevel = '1';
        } elseif ($dbRole === 'keuangan' || $dbRole === 'keu' || str_contains($jabatanLower, 'keuangan')) {
            $roleKode = 'KEUANGAN';
            $userLevel = '2';
        } elseif ($nik === '1711161' || ($dbRole === 'kspi' && $nik === '1711161')) {
            $roleKode = 'KSPI';
            $userLevel = '5';
        } elseif ($nik === '1711571' || $nik === '1711251' || $dbRole === 'kadiv' || $dbRole === 'kadivkategori') {
            $roleKode = 'KADIV';
            $userLevel = '5';
            if ($nik === '1711571') {
                $divisiKadiv = 'administrasi';
            } elseif ($nik === '1711251') {
                $divisiKadiv = 'teknik';
            }
        } elseif ($dbRole === 'tpdpk') {
            $roleKode = 'TPDPK';
            $userLevel = '5';
        } else {
            $roleKode = 'PEGAWAI';
            $userLevel = '5';
        }

        // Generate token JWT HS256 resmi yang ditandatangani secara kriptografis
        $secret = config('services.simpeg.jwt_secret') ?: env('JWT_SECRET') ?: config('app.key');
        $header = json_encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $payload = json_encode([
            'iss' => 'simpeg-api',
            'sub' => (string) $pegawai->id,
            'nik' => (string) $pegawai->nik,
            'nama' => (string) $pegawai->name,
            'role' => $roleKode,
            'userlevel' => (string) $userLevel,
            'iat' => time(),
            'exp' => time() + (30 * 86400), // Masa berlaku 30 hari
        ]);

        $b64Header = rtrim(strtr(base64_encode($header), '+/', '-_'), '=');
        $b64Payload = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', "$b64Header.$b64Payload", $secret, true);
        $b64Sig = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        $token = "$b64Header.$b64Payload.$b64Sig";

        AuditLogController::record(
            'LOGIN',
            'Autentikasi (Mobile)',
            'Pengguna berhasil login melalui aplikasi Mobile SIMPEG',
            (string) $pegawai->nik,
            (string) $pegawai->name,
            $roleKode,
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil',
            'data' => [
                'user' => [
                    'id' => $pegawai->id,
                    'nik' => $pegawai->nik,
                    'nama' => $pegawai->name,
                    'name' => $pegawai->name,
                    'gelar' => $pegawai->gelar ?? '',
                    'jabatan' => $pegawai->jabatan ?? '-',
                    'unit_kerja' => $pegawai->unit_kerja ?? 'PDAM Tirta Darma Ayu',
                    'unit_kerja_singkat' => $pegawai->unit_kerja_singkat ?? '',
                    'golongan' => $pegawai->golongan ?? '',
                    'status' => $pegawai->status ?? 'Pegawai Tetap',
                    'tempat_tanggal_lahir' => $pegawai->tempat_tanggal_lahir ?? '',
                    'status_pernikahan' => $pegawai->status_pernikahan ?? '',
                    'alamat' => $pegawai->alamat ?? '',
                    'no_telp' => $pegawai->no_telp ?? '',
                    'foto_url' => $pegawai->foto_url ?? null,
                    'email' => $pegawai->email ?? '',
                    'userlevel' => (string) $userLevel,
                    'role' => $roleKode,
                    'divisi_kadiv' => $divisiKadiv,
                    'must_change_password' => (bool) ($pegawai->must_change_password ?? false),
                ],
                'token' => $token,
            ]
        ]);
    }

    /**
     * Auth - Ganti Password (Wajib Terautentikasi)
     */
    public function gantiPassword(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $targetNik = (string) trim($request->input('nik', $authUser->nik));
        if ($targetNik !== (string) $authUser->nik) {
            return response()->json([
                'success' => false,
                'message' => 'Anda hanya berhak mengganti password akun Anda sendiri.',
            ], 403);
        }

        $request->validate([
            'old_password' => 'nullable|string',
            'password_lama' => 'nullable|string',
            'new_password' => 'nullable|string|min:6',
            'password_baru' => 'nullable|string|min:6',
        ]);

        $oldPassword = (string) ($request->input('old_password') ?? $request->input('password_lama') ?? '');
        $newPassword = (string) ($request->input('new_password') ?? $request->input('password_baru') ?? '');

        if ($oldPassword === '') {
            return response()->json([
                'success' => false,
                'message' => 'Password lama wajib diisi.',
            ], 422);
        }

        if ($newPassword === '' || strlen($newPassword) < 6) {
            return response()->json([
                'success' => false,
                'message' => 'Password baru minimal 6 karakter.',
            ], 422);
        }

        if ($oldPassword === $newPassword) {
            return response()->json([
                'success' => false,
                'message' => 'Password baru tidak boleh sama dengan password lama.',
            ], 422);
        }

        $pegawai = $authUser;

        if (empty($pegawai->password) || ! password_verify($oldPassword, $pegawai->password)) {
            return response()->json(['success' => false, 'message' => 'Password lama salah.'], 400);
        }

        // Update password baru langsung di tabel pegawai lokal
        $hashed = bcrypt($newPassword);
        try {
            DB::table('pegawai')->where('id', $pegawai->id)->update([
                'password' => $hashed,
                'must_change_password' => false,
            ]);

            AuditLogController::record(
                'UPDATE',
                'Keamanan (Mobile)',
                'Pegawai memperbarui kata sandi akun melalui aplikasi mobile',
                (string) $pegawai->nik,
                (string) ($pegawai->name ?? $pegawai->nama),
                $pegawai->role ?? 'Pegawai',
                $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
            );
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController gantiPassword error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan perubahan password.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diperbarui dan tersimpan di database.',
        ]);
    }

    /**
     * List Semua Data Pegawai (butuh header X-API-KEY)
     * Dioptimalkan dengan Cache in-memory agar respon instan (<5ms)
     */
    public function listPegawai(Request $request)
    {
        $keyword = strtolower(trim((string) $request->query('search', '')));
        $perPage = min((int) $request->query('per_page', 50), 200) ?: 50;
        $page = max((int) $request->query('page', 1), 1);

        // Cache seluruh master data pegawai (554 records) selama 10 menit
        // Mengeliminasi latency round-trip 500ms+ ke database Supabase Cloud di Singapore
        $allPegawai = Cache::remember('pegawai_master_cache', 600, function () {
            return DB::table('pegawai')
                ->select(['id', 'nik', 'name', 'gelar', 'jabatan', 'unit_kerja', 'unit_kerja_singkat', 'golongan', 'status', 'role', 'branch_id'])
                ->orderBy('name')
                ->get();
        });

        if ($keyword !== '') {
            $filtered = $allPegawai->filter(function ($p) use ($keyword) {
                return (isset($p->name) && stripos((string) $p->name, $keyword) !== false)
                    || (isset($p->nik) && stripos((string) $p->nik, $keyword) !== false)
                    || (isset($p->unit_kerja) && stripos((string) $p->unit_kerja, $keyword) !== false);
            })->values();
        } else {
            $filtered = $allPegawai;
        }

        $authUser = $request->attributes->get('auth_user');
        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower((string) ($authUser->role ?? ''));
        $isPrivileged = $authUser && (in_array($userLevel, ['1', '2', '7'], true) || in_array($dbRole, ['sdm', 'admin', 'keuangan', 'direktur', 'kspi', 'kadiv', 'tpdpk'], true));

        $total = $filtered->count();
        $lastPage = max((int) ceil($total / $perPage), 1);
        $offset = ($page - 1) * $perPage;
        $items = $filtered->slice($offset, $perPage)->values()->map(function ($p) use ($isPrivileged) {
            if ($isPrivileged) {
                return $p;
            }
            $row = clone $p;
            unset($row->role, $row->branch_id);
            return $row;
        });

        return response()->json([
            'success' => true,
            'message' => 'Data pegawai berhasil diambil',
            'data' => $items,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }

    /**
     * Profil Pegawai Lengkap (Mengambil dari Supabase)
     */
    public function profile(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $keluarga = DB::table('keluarga')->where('pegawai_id', $pegawai->id)->orderByDesc('id')->get();
        $pendidikan = DB::table('pendidikan')->where('pegawai_id', $pegawai->id)->orderByDesc('tahun_lulus')->orderByDesc('id')->get();
        $riwayatGol = DB::table('riwayat_golongan')->where('pegawai_id', $pegawai->id)->orderByDesc('tmt')->orderByDesc('id')->get();
        $riwayatJab = DB::table('riwayat_jabatan')->where('pegawai_id', $pegawai->id)->orderByDesc('tmt')->orderByDesc('id')->get();
        $prestasi = DB::table('prestasi')->where('pegawai_id', $pegawai->id)->orderByDesc('id')->get();

        // Muat data CV tambahan (diklat, sertifikasi, kompetensi, biodata) jika sudah diisi pegawai di web
        $cvExtra = ['biodata' => [], 'diklat' => [], 'sertifikasi' => [], 'kompetensi' => []];
        $cvPathById = storage_path('app/cv_pegawai_' . $pegawai->id . '.json');
        $cvPathByNik = storage_path('app/cv_pegawai_' . $pegawai->nik . '.json');
        $cvPath = file_exists($cvPathById) ? $cvPathById : (file_exists($cvPathByNik) ? $cvPathByNik : null);
        if ($cvPath) {
            $decoded = json_decode(file_get_contents($cvPath), true);
            if (is_array($decoded)) {
                $cvExtra = array_merge($cvExtra, $decoded);
            }
        }

        $latestGolText = $riwayatGol->first()->golongan ?? ($pegawai->golongan ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Data profil berhasil diambil',
            'data' => [
                'id' => $pegawai->id,
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'name' => $pegawai->name,
                'gelar' => $pegawai->gelar,
                'jabatan' => $pegawai->jabatan,
                'unit_kerja' => $pegawai->unit_kerja ?? 'PDAM Tirta Darma Ayu',
                'branch_id' => $pegawai->branch_id ?? null,
                'golongan' => $latestGolText,
                'golongan_master' => $pegawai->golongan,
                'status' => $pegawai->status ?? 'Pegawai Tetap',
                'tempat_tanggal_lahir' => $pegawai->tempat_tanggal_lahir,
                'status_pernikahan' => $pegawai->status_pernikahan,
                'alamat' => $pegawai->alamat,
                'no_telp' => $pegawai->no_telp,
                'email' => $pegawai->email ?? ($cvExtra['biodata']['email'] ?? null),
                'foto_url' => $pegawai->foto_url,
                'keluarga' => $keluarga,
                'pendidikan' => $pendidikan,
                'riwayat_golongan' => $riwayatGol,
                'riwayat_jabatan' => $riwayatJab,
                'prestasi' => $prestasi,
                'diklat' => $cvExtra['diklat'] ?? [],
                'sertifikasi' => $cvExtra['sertifikasi'] ?? [],
                'kompetensi' => $cvExtra['kompetensi'] ?? [],
            ],
        ]);
    }

    /**
     * Parse [tahun, bulan] dari label periode (mis. "NOVEMBER 2026", "Oktober 2026").
     */
    protected function parsePeriodeYearMonth(?string $label, int $fallbackYear = 0, int $fallbackMonth = 0): array
    {
        $tahun = $fallbackYear;
        $bulan = $fallbackMonth;
        $text = trim((string) $label);

        if ($text !== '') {
            $bulanMap = [
                'januari' => 1, 'january' => 1,
                'februari' => 2, 'february' => 2,
                'maret' => 3, 'march' => 3,
                'april' => 4,
                'mei' => 5, 'may' => 5,
                'juni' => 6, 'june' => 6,
                'juli' => 7, 'july' => 7,
                'agustus' => 8, 'august' => 8,
                'september' => 9,
                'oktober' => 10, 'october' => 10,
                'november' => 11,
                'desember' => 12, 'december' => 12,
            ];
            $lower = strtolower($text);
            foreach ($bulanMap as $name => $num) {
                if (str_contains($lower, $name)) {
                    $bulan = $num;
                    break;
                }
            }
            if (preg_match('/\b(20\d{2})\b/', $text, $m)) {
                $tahun = (int) $m[1];
            }
        }

        return [$tahun, $bulan];
    }

    /**
     * Enrich baris payroll dengan nominal lembur dari tabel prestasi untuk periode yang sama.
     */
    protected function enrichPayrollLembur(object $payroll, $pegawaiId): object
    {
        $prefix = sprintf('%04d-%02d', (int) ($payroll->tahun ?? now()->year), (int) ($payroll->bulan ?? now()->month));
        $monthPadded = str_pad((int) ($payroll->bulan ?? now()->month), 2, '0', STR_PAD_LEFT);
        try {
            $pRow = DB::table('prestasi')
                ->where('pegawai_id', $pegawaiId)
                ->where(function ($q) use ($prefix, $payroll, $monthPadded) {
                    $q->where('tanggal', 'like', "$prefix%")
                      ->orWhere('tanggal', 'like', "%{$payroll->tahun}-$monthPadded-%")
                      ->orWhere('tanggal', 'like', "%{$payroll->tahun}-{$payroll->bulan}-%");
                })
                ->orderByDesc('id')
                ->first();
            if ($pRow) {
                $meta = json_decode($pRow->keterangan ?? '{}', true) ?: [];
                $jam = (float) ($meta['jam_lembur'] ?? ($pRow->jam_lembur ?? 0));
                $nominal = (int) ($meta['nominal_lembur'] ?? round($jam * \App\Http\Controllers\PrestasiController::RATE_LEMBUR_PER_JAM));
                $selisih = $nominal - (int) ($payroll->lembur ?? 0);
                $payroll->lembur = $nominal;
                $payroll->total_pendapatan = (int) ($payroll->total_pendapatan ?? 0) + $selisih;
                $payroll->gaji_bersih = (int) ($payroll->gaji_bersih ?? 0) + $selisih;
            }
        } catch (\Throwable $e) {}

        return $payroll;
    }

    /**
     * Payroll - Slip Gaji Bulanan
     */
    public function slipGaji(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $hasExplicitPeriod = $request->filled('bulan') || $request->filled('tahun');
        $bulanReq = $request->filled('bulan') ? (int) $request->bulan : (int) now()->month;
        $tahunReq = $request->filled('tahun') ? (int) $request->tahun : (int) now()->year;

        if ($hasExplicitPeriod) {
            $payroll = DB::table('payroll')
                ->where('pegawai_id', $pegawai->id)
                ->where('bulan', $bulanReq)
                ->where('tahun', $tahunReq)
                ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                ->orderByDesc('id')
                ->first();
        } else {
            // Default: ambil periode payroll terbaru yang sudah diterbitkan
            $payroll = DB::table('payroll')
                ->where('pegawai_id', $pegawai->id)
                ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                ->orderByDesc('tahun')
                ->orderByDesc('bulan')
                ->orderByDesc('id')
                ->first();
        }

        $bulanNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $namaBulan = $bulanNames[$bulanReq] ?? ('Bulan ' . $bulanReq);

        if (! $payroll) {
            $pendingQuery = DB::table('payroll')->where('pegawai_id', $pegawai->id);
            if ($hasExplicitPeriod) {
                $pendingQuery->where('bulan', $bulanReq)->where('tahun', $tahunReq);
            } else {
                $pendingQuery->orderByDesc('tahun')->orderByDesc('bulan')->orderByDesc('id');
            }
            $pendingPayroll = $pendingQuery->first();

            $msg = $pendingPayroll
                ? ($hasExplicitPeriod
                    ? "Slip gaji periode $namaBulan $tahunReq masih dalam proses verifikasi & approval berjenjang."
                    : 'Slip gaji terbaru masih dalam proses verifikasi & approval berjenjang.')
                : ($hasExplicitPeriod
                    ? "Belum ada slip gaji yang diterbitkan untuk periode $namaBulan $tahunReq."
                    : 'Belum ada slip gaji yang diterbitkan.');

            return response()->json([
                'success' => false,
                'message' => $msg,
                'data' => [
                    'nik' => $pegawai->nik,
                    'nama' => $pegawai->name,
                    'jabatan' => $pegawai->jabatan,
                    'bulan' => $bulanReq,
                    'tahun' => $tahunReq,
                    'status_proses' => $pendingPayroll ? ($pendingPayroll->status ?? 'draft') : null,
                    'payroll' => null,
                ],
            ]);
        }

        $payroll = $this->enrichPayrollLembur($payroll, $pegawai->id);

        $payrolls = DB::table('payroll')
            ->where('pegawai_id', $pegawai->id)
            ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($row) => $this->enrichPayrollLembur($row, $pegawai->id));

        return response()->json([
            'success' => true,
            'message' => 'Data slip gaji berhasil diambil',
            'data' => [
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'jabatan' => $pegawai->jabatan,
                'payroll' => $payroll,
                'history' => $payrolls,
            ],
        ]);
    }

    /**
     * Payroll - Slip THR
     */
    public function slipThr(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $hasExplicitYear = $request->filled('tahun');
        $tahunReq = $hasExplicitYear ? (int) $request->tahun : (int) now()->year;

        if ($hasExplicitYear) {
            $thr = DB::table('thr')
                ->where('pegawai_id', $pegawai->id)
                ->where('tahun', $tahunReq)
                ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                ->orderByDesc('id')
                ->first();
        } else {
            $thr = DB::table('thr')
                ->where('pegawai_id', $pegawai->id)
                ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                ->orderByDesc('tahun')
                ->orderByDesc('id')
                ->first();
        }

        if (! $thr) {
            return response()->json([
                'success' => false,
                'message' => $hasExplicitYear
                    ? "Belum ada slip THR yang diterbitkan untuk tahun $tahunReq."
                    : 'Belum ada slip THR yang diterbitkan.',
                'data' => [
                    'nik' => $pegawai->nik,
                    'nama' => $pegawai->name,
                    'tahun' => $tahunReq,
                    'thr' => null,
                ],
            ]);
        }

        $thrs = DB::table('thr')
            ->where('pegawai_id', $pegawai->id)
            ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
            ->orderByDesc('tahun')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Data slip THR berhasil diambil',
            'data' => [
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'thr' => $thr,
                'history' => $thrs,
            ],
        ]);
    }

    /**
     * Payroll - Slip Tunjangan Pendidikan (Regulasi 2026 - Format Gambar 1)
     */
    public function tunjanganPendidikan(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $items = DB::table('tunjangan_pendidikan')
            ->where('pegawai_id', $pegawai->id)
            ->orderByDesc('id')
            ->get();

        $formatted = $items->map(function ($it) use ($pegawai) {
            $gapok = (float) ($it->gapok ?? 0);
            $tIstri = (float) ($it->tunjangan_istri ?? 0);
            $tAnak = (float) ($it->tunjangan_anak ?? 0);
            $jmlPendapatan = $gapok + $tIstri + $tAnak;

            $potKoperasi = (float) ($it->potongan_koperasi ?? 0);
            $potKas = (float) ($it->potongan_kas ?? 0);
            $jmlPotongan = $potKoperasi + $potKas;
            $diterima = max(0, $jmlPendapatan - $jmlPotongan);

            $bulanLabel = $it->bulan_label ?? ('JULI ' . date('Y'));
            $fallbackYear = ! empty($it->created_at) ? (int) date('Y', strtotime((string) $it->created_at)) : (int) date('Y');
            [$sortYear, $sortMonth] = $this->parsePeriodeYearMonth($bulanLabel, $fallbackYear, 0);

            return [
                'id' => $it->id,
                'pegawai_id' => $pegawai->id,
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'jabatan' => $pegawai->jabatan ?? '-',
                'unit_kerja' => $pegawai->unit_kerja ?? '-',
                'golongan' => $pegawai->golongan_detail ?? ($pegawai->golongan ?? '-'),
                'bulan_label' => $bulanLabel,
                'tahun' => $sortYear,
                'bulan' => $sortMonth,
                'gapok' => $gapok,
                'tunjangan_istri' => $tIstri,
                'tunjangan_anak' => $tAnak,
                'jumlah_pendapatan' => $jmlPendapatan,
                'potongan_koperasi' => $potKoperasi,
                'potongan_kas' => $potKas,
                'jumlah_potongan' => $jmlPotongan,
                'diterima' => $diterima,
                'created_at' => $it->created_at,
            ];
        })->sort(function ($a, $b) {
            return [$b['tahun'], $b['bulan'], (int) $b['id']]
                <=> [$a['tahun'], $a['bulan'], (int) $a['id']];
        })->values();

        // Also check gaji_13 for historical records
        $gaji13List = DB::table('gaji_13')
            ->where('pegawai_id', $pegawai->id)
            ->orderByDesc('tahun')
            ->get();

        return response()->json([
            'success' => true,
            'message' => ($formatted->isNotEmpty() || $gaji13List->isNotEmpty()) ? 'Data Tunjangan Pendidikan berhasil diambil' : 'Belum ada data Tunjangan Pendidikan.',
            'data' => [
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'jabatan' => $pegawai->jabatan ?? '-',
                'unit_kerja' => $pegawai->unit_kerja ?? '-',
                'golongan' => $pegawai->golongan_detail ?? ($pegawai->golongan ?? '-'),
                'tunjangan_pendidikan' => $formatted,
                'tunjangan_pendidikan_terbaru' => $formatted->first(),
                'history_gaji_13' => $gaji13List,
            ],
        ]);
    }

    /**
     * Payroll - Gaji 13 / Tunjangan Pendidikan
     */
    public function slipGaji13(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $tahunReq = $request->filled('tahun') ? (int) $request->tahun : (int) now()->year;

        $gaji13 = DB::table('gaji_13')
            ->where('pegawai_id', $pegawai->id)
            ->where('tahun', $tahunReq)
            ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
            ->first();

        $pemecahan = null;
        if ($gaji13) {
            $pemecahan = \App\Http\Controllers\GajiTigabelasController::hitungPemecahanGaji13((array) $gaji13);
        }

        $latestTP = DB::table('tunjangan_pendidikan')->where('pegawai_id', $pegawai->id)->orderByDesc('id')->first();

        return response()->json([
            'success' => true,
            'message' => ($gaji13 || $latestTP) ? 'Data Gaji 13 / Tunjangan Pendidikan berhasil diambil' : 'Belum ada data Gaji 13 yang diterbitkan.',
            'data' => [
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'jabatan' => $pegawai->jabatan ?? '-',
                'unit_kerja' => $pegawai->unit_kerja ?? '-',
                'golongan' => $pegawai->golongan_detail ?? ($pegawai->golongan ?? '-'),
                'gaji_13' => $gaji13,
                'pemecahan' => $pemecahan,
                'tunjangan_pendidikan_terbaru' => $latestTP,
            ],
        ]);
    }

    /**
     * Payroll - Insentif (Mendukung Insentif Pendidikan dan Insentif Bulanan)
     */
    public function insentif(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $sumber = $request->get('sumber', 'all');
        $items = collect();

        // 1. Jika sumber khusus gaji13
        if ($sumber === 'gaji13') {
            try {
                $fromGaji13 = DB::table('gaji_13')
                    ->where('pegawai_id', $pegawai->id)
                    ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                    ->orderByDesc('tahun')
                    ->get();
                if ($fromGaji13->isNotEmpty()) {
                    $items = $items->merge($fromGaji13);
                }
            } catch (\Throwable $e) {}
        } else {
            // 2. Ambil dari tabel insentif (Insentif Pendidikan 2026 & Insentif Mandiri dari SDM)
            try {
                $fromInsentif = DB::table('insentif')
                    ->where('pegawai_id', $pegawai->id)
                    ->orderByDesc('created_at')
                    ->get();
                if ($fromInsentif->isNotEmpty()) {
                    $items = $items->merge($fromInsentif);
                }
            } catch (\Throwable $e) {}

            // 3. Ambil dari tabel payroll yang sudah terbit / final (Insentif Bulanan)
            if ($sumber !== 'pendidikan_only') {
                try {
                    $fromPayroll = DB::table('payroll')
                        ->where('pegawai_id', $pegawai->id)
                        ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                        ->orderByDesc('tahun')
                        ->orderByDesc('bulan')
                        ->get();
                    if ($fromPayroll->isNotEmpty()) {
                        $items = $items->merge($fromPayroll);
                    }
                } catch (\Throwable $e) {}
            }
        }

        $bulanNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $formattedList = $items->map(function ($r) use ($bulanNames, $pegawai) {
            $isGaji13 = isset($r->gaji13_diterima) || isset($r->pembagi_insentif) || (isset($r->kategori) && $r->kategori === 'gaji13');
            if ($isGaji13) {
                $pemecahan = \App\Http\Controllers\GajiTigabelasController::hitungPemecahanGaji13((array) $r);
                $ins = $pemecahan['insentif'];
                $tahun = (int) ($r->tahun ?? date('Y'));
                $periode = "Gaji 13 Tahun $tahun";

                return [
                    'id' => $r->id,
                    'pegawai_id' => $pegawai->id,
                    'nik' => $pegawai->nik,
                    'nama' => $pegawai->name,
                    'jabatan' => $pegawai->jabatan,
                    'unit_kerja' => $pegawai->unit_kerja,
                    'golongan' => $pegawai->golongan,
                    'periode' => $periode,
                    'bulan' => 0,
                    'tahun' => $tahun,
                    'status' => 'Terbit & Final',
                    'disetujui_oleh' => $r->disetujui_oleh ?? 'Nurpan, S.E., M.Si.',
                    // Penerimaan
                    'insentif_jabatan' => $ins['insentif_jabatan'],
                    'insentif_prestasi' => $ins['insentif_prestasi'],
                    'insentif_transportasi' => $ins['insentif_transportasi'],
                    'insentif_pangan' => $ins['insentif_pangan'],
                    'insentif_bpjs_kesehatan' => $ins['insentif_bpjs_kesehatan'],
                    'insentif_perumahan' => $ins['insentif_perumahan'],
                    'insentif_bpjs_tenaga_kerja' => $ins['insentif_bpjs_tenaga_kerja'],
                    'insentif_perusahaan' => $ins['insentif_perusahaan'],
                    'lembur' => $ins['lembur'],
                    'insentif_pajak' => $ins['insentif_pajak'],
                    'insentif_air_minum' => $ins['insentif_air_minum'],
                    'insentif_komunikasi' => $ins['insentif_komunikasi'],
                    'total_insentif' => $ins['total_insentif'],
                    'insentif_bruto' => $ins['total_insentif'],
                    // Potongan Insentif
                    'potongan_sanksi_perusahaan' => $ins['potongan_sanksi_perusahaan'],
                    'potongan_trandist_pmi_lain' => $ins['potongan_trandist_pmi_lain'],
                    'potongan_dapenma' => $ins['potongan_dapenma'],
                    'potongan_bpjs_tenaga_kerja' => $ins['potongan_bpjs_tenaga_kerja'],
                    'potongan_perumahan' => $ins['potongan_perumahan'],
                    'potongan_tunjangan_perusahaan' => $ins['potongan_tunjangan_perusahaan'],
                    'potongan_korpri' => $ins['potongan_korpri'],
                    'potongan_pajak' => $ins['potongan_pajak'],
                    'potongan_bpjs_kesehatan' => $ins['potongan_bpjs_kesehatan'],
                    // Potongan Non-Insentif
                    'potongan_koperasi' => $ins['potongan_koperasi'],
                    'potongan_darma_wanita' => $ins['potongan_darma_wanita'],
                    'potongan_rekening_air_minum' => $ins['potongan_rekening_air_minum'],
                    'potongan_kas' => $ins['potongan_kas'],
                    'potongan_bank_bjb' => $ins['potongan_bank_bjb'],
                    'potongan_bank_bjbs' => $ins['potongan_bank_bjbs'],
                    'potongan_bank_btn' => $ins['potongan_bank_btn'],
                    'potongan_bank_bpr' => $ins['potongan_bank_bpr'],
                    'potongan_asuransi' => $ins['potongan_asuransi'],
                    'potongan_zakat_profesi' => $ins['potongan_zakat_profesi'],
                    // Totals
                    'total_potongan_insentif' => $ins['total_potongan_insentif'],
                    'total_potongan_non_insentif' => $ins['total_potongan_non_insentif'],
                    'total_potongan' => $ins['total_potongan'],
                    'insentif_diterima' => $ins['insentif_diterima'],
                    'gaji_bersih' => $ins['insentif_diterima'],
                ];
            }

            $bulan = (int) ($r->bulan ?? 0);
            $tahun = (int) ($r->tahun ?? 0);
            $fallbackYear = $tahun > 0 ? $tahun : (isset($r->created_at) ? (int) date('Y', strtotime($r->created_at)) : (int) date('Y'));
            $fallbackMonth = $bulan > 0 ? $bulan : (isset($r->created_at) ? (int) date('n', strtotime($r->created_at)) : 1);
            if (! empty($r->periode)) {
                [$parsedYear, $parsedMonth] = $this->parsePeriodeYearMonth((string) $r->periode, $fallbackYear, $fallbackMonth);
                if ($tahun <= 0) $tahun = $parsedYear;
                if ($bulan <= 0) $bulan = $parsedMonth;
            } else {
                $tahun = $fallbackYear;
                $bulan = $fallbackMonth;
            }
            $bName = $bulanNames[$bulan] ?? ('Bulan ' . $bulan);
            $periode = !empty($r->periode) ? $r->periode : "$bName $tahun";
            $isFromPayroll = property_exists($r, 'gapok') && ! property_exists($r, 'insentif_jabatan');

            // Penerimaan Insentif (Non-Gapok PDAM)
            $insentifJabatan = (int) ($r->tunjangan_jabatan ?? ($r->insentif_jabatan ?? 0));
            $insentifPrestasi = (int) ($r->tunjangan_prestasi ?? ($r->insentif_prestasi ?? 0));
            $insentifTransportasi = (int) ($r->tunjangan_transportasi ?? ($r->insentif_transportasi ?? 0));
            $insentifPangan = (int) ($r->tunjangan_pangan ?? ($r->insentif_pangan ?? 0));
            $insentifBpjsKes = (int) ($r->tunjangan_bpjs_kesehatan ?? ($r->tunjangan_bpjskes ?? ($r->insentif_bpjs_kesehatan ?? 0)));
            $insentifPerumahan = (int) ($r->tunjangan_perumahan ?? ($r->insentif_perumahan ?? 0));
            $insentifBpjstk = (int) ($r->tunjangan_bpjs_tenaga_kerja ?? ($r->tunjangan_bpjstk ?? ($r->insentif_bpjs_tenaga_kerja ?? 0)));
            $insentifPerusahaan = (int) ($r->tunjangan_perusahaan ?? ($r->insentif_perusahaan ?? 0));
            $lembur = (int) ($r->lembur ?? 0);
            $insentifPajak = (int) ($r->tunjangan_pajak ?? ($r->insentif_pajak ?? 0));
            $insentifAirMinum = (int) ($r->tunjangan_air_minum ?? ($r->tunjangan_airminum ?? ($r->insentif_air_minum ?? 0)));
            $insentifKomunikasi = (int) ($r->tunjangan_komunikasi ?? ($r->insentif_komunikasi ?? 0));

            $totalInsentif = $insentifJabatan + $insentifPrestasi + $insentifTransportasi + $insentifPangan +
                $insentifBpjsKes + $insentifPerumahan + $insentifBpjstk + $insentifPerusahaan +
                $lembur + $insentifPajak + $insentifAirMinum + $insentifKomunikasi;

            // Potongan Insentif
            $potSanksi = (int) ($r->potongan_sanksi_perusahaan ?? ($r->potongan_sanksi ?? 0));
            $potPmi = (int) ($r->potongan_trandist_pmi_lain ?? ($r->potongan_pmi_lain ?? ($r->potongan_lain ?? 0)));
            $potDapenma = (int) ($r->potongan_dapenma ?? 0);
            $potBpjstk = (int) ($r->potongan_bpjs_tenaga_kerja ?? ($r->potongan_bpjstk ?? 0));
            $potPerumahan = (int) ($r->potongan_perumahan ?? 0);
            $potTperusahaan = (int) ($r->potongan_tunjangan_perusahaan ?? ($r->potongan_insentif_perusahaan ?? ($r->potongan_tperusahaan ?? 0)));
            $potKorpri = (int) ($r->potongan_korpri ?? 0);
            $potPajak = (int) ($r->potongan_pajak ?? 0);
            $potBpjskes = (int) ($r->potongan_bpjs_kesehatan ?? ($r->potongan_bpjskes ?? 0));

            $totalPotonganInsentif = $potSanksi + $potPmi + $potDapenma + $potBpjstk + $potPerumahan +
                $potTperusahaan + $potKorpri + $potPajak + $potBpjskes;

            // Potongan Non-Insentif
            $potKoperasi = (int) ($r->potongan_koperasi ?? 0);
            $potDarmawanita = (int) ($r->potongan_darma_wanita ?? ($r->potongan_darmawanita ?? 0));
            $potAirMinum = (int) ($r->potongan_rekening_air_minum ?? ($r->potongan_ledeng ?? 0));
            $potKas = (int) ($r->potongan_kas ?? 0);
            $potBjb = (int) ($r->potongan_bank_bjb ?? ($r->potongan_bjb ?? 0));
            $potBjbs = (int) ($r->potongan_bank_bjbs ?? ($r->potongan_bjbs ?? 0));
            $potBtn = (int) ($r->potongan_bank_btn ?? ($r->potongan_btn ?? 0));
            $potBpr = (int) ($r->potongan_bank_bpr ?? ($r->potongan_bpr ?? 0));
            $potAsuransi = (int) ($r->potongan_asuransi ?? 0);
            $potZakat = (int) ($r->potongan_zakat_profesi ?? ($r->potongan_zakat ?? 0));

            $totalPotonganNonInsentif = $potKoperasi + $potDarmawanita + $potAirMinum + $potKas +
                $potBjb + $potBjbs + $potBtn + $potBpr + $potAsuransi + $potZakat;

            $totalPotongan = $totalPotonganInsentif + $totalPotonganNonInsentif;
            $insentifDiterima = max(0, $totalInsentif - $totalPotongan);

            return [
                'id' => $r->id,
                'pegawai_id' => $pegawai->id,
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'jabatan' => $pegawai->jabatan,
                'unit_kerja' => $pegawai->unit_kerja,
                'golongan' => $pegawai->golongan,
                'periode' => $periode,
                'judul' => $r->judul ?? "Slip Insentif $periode",
                'bulan' => $bulan,
                'tahun' => $tahun,
                '_source_rank' => $isFromPayroll ? 1 : 0,
                'status' => 'Terbit & Final',
                'disetujui_oleh' => $r->disetujui_oleh ?? 'Nurpan, S.E., M.Si.',
                // Penerimaan
                'insentif_jabatan' => $insentifJabatan,
                'insentif_prestasi' => $insentifPrestasi,
                'insentif_transportasi' => $insentifTransportasi,
                'insentif_pangan' => $insentifPangan,
                'insentif_bpjs_kesehatan' => $insentifBpjsKes,
                'insentif_perumahan' => $insentifPerumahan,
                'insentif_bpjs_tenaga_kerja' => $insentifBpjstk,
                'insentif_perusahaan' => $insentifPerusahaan,
                'lembur' => $lembur,
                'insentif_pajak' => $insentifPajak,
                'insentif_air_minum' => $insentifAirMinum,
                'insentif_komunikasi' => $insentifKomunikasi,
                'total_insentif' => $totalInsentif,
                'insentif_bruto' => $totalInsentif,
                // Potongan Insentif
                'potongan_sanksi_perusahaan' => $potSanksi,
                'potongan_trandist_pmi_lain' => $potPmi,
                'potongan_dapenma' => $potDapenma,
                'potongan_bpjs_tenaga_kerja' => $potBpjstk,
                'potongan_perumahan' => $potPerumahan,
                'potongan_tunjangan_perusahaan' => $potTperusahaan,
                'potongan_korpri' => $potKorpri,
                'potongan_pajak' => $potPajak,
                'potongan_bpjs_kesehatan' => $potBpjskes,
                // Potongan Non-Insentif
                'potongan_koperasi' => $potKoperasi,
                'potongan_darma_wanita' => $potDarmawanita,
                'potongan_rekening_air_minum' => $potAirMinum,
                'potongan_kas' => $potKas,
                'potongan_bank_bjb' => $potBjb,
                'potongan_bank_bjbs' => $potBjbs,
                'potongan_bank_btn' => $potBtn,
                'potongan_bank_bpr' => $potBpr,
                'potongan_asuransi' => $potAsuransi,
                'potongan_zakat_profesi' => $potZakat,
                // Totals
                'total_potongan_insentif' => $totalPotonganInsentif,
                'total_potongan_non_insentif' => $totalPotonganNonInsentif,
                'total_potongan' => $totalPotongan,
                'insentif_diterima' => $insentifDiterima,
                'gaji_bersih' => $insentifDiterima,
            ];
        });

        $formattedList = $formattedList->sort(function ($a, $b) {
            return [$b['tahun'], $b['bulan'], (int) ($a['_source_rank'] ?? 0), (int) $b['id']]
                <=> [$a['tahun'], $a['bulan'], (int) ($b['_source_rank'] ?? 0), (int) $a['id']];
        })->unique(function ($row) {
            return ($row['tahun'] > 0 && $row['bulan'] > 0)
                ? "{$row['tahun']}-{$row['bulan']}"
                : strtolower(trim((string) ($row['periode'] ?? '')));
        })->map(function ($row) {
            unset($row['_source_rank']);
            return $row;
        })->values();

        $latestInsentif = $formattedList->first();

        return response()->json([
            'success' => true,
            'message' => $latestInsentif ? 'Data insentif berhasil diambil' : 'Belum ada data insentif.',
            'data' => [
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'jabatan' => $pegawai->jabatan,
                'unit_kerja' => $pegawai->unit_kerja,
                'insentif' => $latestInsentif,
                'list' => $formattedList,
            ],
        ]);
    }

    /**
     * Absensi Kehadiran (memprioritaskan rekap bulanan SET Absensi web pada tabel `attendance`,
     * lalu fallback ke presensi harian mobile pada tabel `absensi_harian`).
     */
    public function absensi(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $rekapBulanan = $this->buildAttendanceRekapForPegawai($pegawai->id);

        $data = collect();
        try {
            $data = DB::table('absensi_harian')
                ->where('pegawai_id', $pegawai->id)
                ->orderByDesc('tanggal')
                ->limit(60)
                ->get();
        } catch (\Throwable $e) {
            $data = collect();
        }

        $summary = $this->resolveAbsensiSummary($rekapBulanan, $data);

        return response()->json([
            'success' => true,
            'message' => 'Data absensi berhasil diambil',
            'summary' => $summary,
            'rekap_bulanan' => $rekapBulanan->take(12)->values(),
            'rekap_terbaru' => $rekapBulanan->first(),
            'data' => $data,
        ]);
    }

    /**
     * Susun daftar rekap absensi bulanan dari tabel `attendance` (input/import SDM web)
     * urut periode terbaru ke terlama, dilengkapi rincian jam terlambat & metadata `prestasi`.
     */
    private function buildAttendanceRekapForPegawai(int|string $pegawaiId): \Illuminate\Support\Collection
    {
        try {
            $attendanceRows = DB::table('attendance')
                ->where('pegawai_id', $pegawaiId)
                ->orderByDesc('tahun')
                ->orderByDesc('bulan')
                ->orderByDesc('id')
                ->get();
        } catch (\Throwable $e) {
            return collect();
        }

        if ($attendanceRows->isEmpty()) {
            return collect();
        }

        $hariKerjaDefault = (int) cache()->get('simpeg_hari_kerja', 25);
        $prestasiByYm = $this->loadPrestasiMetaByPeriod($pegawaiId);

        return $attendanceRows->map(function ($r) use ($hariKerjaDefault, $prestasiByYm) {
            $bulan = (int) ($r->bulan ?? now()->month);
            $tahun = (int) ($r->tahun ?? now()->year);
            $meta = \App\Http\Controllers\AbsensiController::decodeBulanLabelMeta(
                $r->bulan_label ?? null,
                $bulan,
                $tahun
            );

            $hasDetail = ! empty($meta['has_detail']);
            $telatCol = (int) ($r->telat ?? 0);
            $telatA = $hasDetail ? (int) $meta['telat_a'] : $telatCol;
            $telatB = (int) $meta['telat_b'];
            $telatC = (int) $meta['telat_c'];
            $telatD = (int) $meta['telat_d'];
            $pulangCepat = (int) $meta['pulang_cepat'];
            $noInOut = (int) $meta['no_in_out'];
            $apelHariBesar = (int) $meta['apel_hari_besar'];

            $totalTelat = $hasDetail
                ? ($telatA + $telatB + $telatC + $telatD + $pulangCepat + $noInOut)
                : $telatCol;

            $pMeta = $prestasiByYm["{$tahun}-{$bulan}"] ?? [];
            $izinPres = (int) ($pMeta['izin_ket'] ?? 0)
                + (int) ($pMeta['izin_non_ket'] ?? 0)
                + (int) ($pMeta['sakit_ket'] ?? 0)
                + (int) ($pMeta['sakit_non_ket'] ?? 0)
                + (int) ($pMeta['cuti'] ?? 0);
            $izinCol = (int) ($r->izin ?? 0);

            return [
                'id' => (int) ($r->id ?? 0),
                'pegawai_id' => $r->pegawai_id,
                'tahun' => $tahun,
                'bulan' => $bulan,
                'bulan_label' => $meta['label'],
                'tgl_rekap_absen' => $meta['tgl_rekap_absen'] ?: sprintf('%04d-%02d-01', $tahun, $bulan),
                'hari_kerja' => $hariKerjaDefault,
                'hadir' => (int) ($r->hadir ?? 0),
                'telat' => $totalTelat,
                'izin' => $izinCol > 0 ? $izinCol : $izinPres,
                'telat_a' => $telatA,
                'telat_b' => $telatB,
                'telat_c' => $telatC,
                'telat_d' => $telatD,
                'pulang_cepat' => $pulangCepat,
                'no_in_out' => $noInOut,
                'apel_hari_besar' => $apelHariBesar,
                'alpha' => (int) ($pMeta['alpha'] ?? 0),
                'dinas_luar' => (int) ($pMeta['dinas_luar'] ?? 0),
                'cuti' => (int) ($pMeta['cuti'] ?? 0),
            ];
        })->unique(fn ($item) => "{$item['tahun']}-{$item['bulan']}")->values();
    }

    /**
     * Ambil metadata ketidakhadiran bulanan opsional dari tabel `prestasi` per `tahun-bulan`.
     */
    private function loadPrestasiMetaByPeriod(int|string $pegawaiId): array
    {
        $byYm = [];
        try {
            $rows = DB::table('prestasi')
                ->where('pegawai_id', $pegawaiId)
                ->orderByDesc('id')
                ->get();
            foreach ($rows as $row) {
                $tglStr = trim((string) ($row->tanggal ?? $row->created_at ?? ''));
                $ts = $tglStr !== '' ? strtotime($tglStr) : false;
                if (! $ts) {
                    continue;
                }
                $ym = date('Y-n', $ts);
                if (isset($byYm[$ym])) {
                    continue;
                }
                $rawKet = trim((string) ($row->keterangan ?? ''));
                if ($rawKet !== '' && str_starts_with($rawKet, '{')) {
                    $decoded = json_decode($rawKet, true);
                    if (is_array($decoded)) {
                        $byYm[$ym] = $decoded;
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $byYm;
    }

    /**
     * Tentukan objek `summary` untuk endpoint absensi berdasarkan prioritas:
     * 1) periode terbaru di `attendance`, 2) presensi harian `absensi_harian`, 3) ringkasan kosong bulan berjalan.
     */
    private function resolveAbsensiSummary(\Illuminate\Support\Collection $rekapBulanan, \Illuminate\Support\Collection $dailyRows): array
    {
        if ($rekapBulanan->isNotEmpty()) {
            $latest = $rekapBulanan->first();

            return [
                'bulan_label' => $latest['bulan_label'],
                'tahun' => $latest['tahun'],
                'bulan' => $latest['bulan'],
                'hari_kerja' => $latest['hari_kerja'],
                'hadir' => $latest['hadir'],
                'telat' => $latest['telat'],
                'izin' => $latest['izin'],
                'telat_a' => $latest['telat_a'],
                'telat_b' => $latest['telat_b'],
                'telat_c' => $latest['telat_c'],
                'telat_d' => $latest['telat_d'],
                'pulang_cepat' => $latest['pulang_cepat'],
                'no_in_out' => $latest['no_in_out'],
                'apel_hari_besar' => $latest['apel_hari_besar'],
                'has_data' => true,
                'sumber' => 'attendance',
            ];
        }

        if ($dailyRows->isNotEmpty()) {
            $firstDateStr = (string) ($dailyRows->first()->tanggal ?? '');
            $ts = $firstDateStr !== '' ? strtotime($firstDateStr) : false;
            $refTs = $ts ?: time();
            $refYm = date('Y-m', $refTs);
            $refYear = (int) date('Y', $refTs);
            $refMonth = (int) date('n', $refTs);
            $bulanNama = \App\Http\Controllers\AbsensiController::BULAN[$refMonth] ?? date('F', $refTs);

            $monthRows = $dailyRows->filter(function ($r) use ($refYm) {
                return str_starts_with((string) ($r->tanggal ?? ''), $refYm);
            });

            return [
                'bulan_label' => "{$bulanNama} {$refYear}",
                'tahun' => $refYear,
                'bulan' => $refMonth,
                'hari_kerja' => 0,
                'hadir' => $monthRows->filter(fn ($r) => strtoupper((string) ($r->status ?? '')) === 'HADIR')->count(),
                'telat' => $monthRows->filter(fn ($r) => strtoupper((string) ($r->status ?? '')) === 'TELAT')->count(),
                'izin' => $monthRows->filter(fn ($r) => in_array(strtoupper((string) ($r->status ?? '')), ['IZIN', 'SAKIT', 'CUTI'], true))->count(),
                'has_data' => true,
                'sumber' => 'absensi_harian',
            ];
        }

        $now = now();
        $bulanNama = \App\Http\Controllers\AbsensiController::BULAN[(int) $now->month] ?? $now->translatedFormat('F');

        return [
            'bulan_label' => "{$bulanNama} {$now->year}",
            'tahun' => (int) $now->year,
            'bulan' => (int) $now->month,
            'hari_kerja' => 0,
            'hadir' => 0,
            'telat' => 0,
            'izin' => 0,
            'has_data' => false,
            'sumber' => null,
        ];
    }

    /**
     * Clock-In Absensi Mobile
     */
    public function checkinAbsensi(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $request->validate([
            'nik' => 'nullable|string',
            'latitude' => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
            'foto_url' => 'nullable|string',
            'keterangan' => 'nullable|string',
        ]);

        $requestedNik = $request->input('nik');
        if (! empty($requestedNik) && (string) $requestedNik !== (string) $authUser->nik) {
            return response()->json([
                'success' => false,
                'message' => 'Anda hanya dapat melakukan absensi untuk diri Anda sendiri.',
            ], 403);
        }

        $pegawai = $authUser;

        $now = now();
        $alreadyCheckedIn = DB::table('absensi_harian')
            ->where('pegawai_id', $pegawai->id)
            ->where('tanggal', $now->toDateString())
            ->exists();
        if ($alreadyCheckedIn) {
            return response()->json([
                'success' => false,
                'message' => 'Anda sudah melakukan absensi masuk hari ini.',
            ], 409);
        }

        $status = $now->hour >= 8 ? 'telat' : 'hadir';
        $inserted = DB::table('absensi_harian')->insertGetId([
            'pegawai_id' => $pegawai->id,
            'tanggal' => $now->toDateString(),
            'jam_masuk' => $now->toDateTimeString(),
            'status' => $status,
            'keterangan' => $request->keterangan ?? 'Absen Mobile App',
            'foto_url' => $request->foto_url,
            'lat' => $request->latitude,
            'lng' => $request->longitude,
            'created_at' => $now,
        ]);

        AuditLogController::record(
            'PRESENSI',
            'Absensi (Mobile)',
            "Pegawai melakukan presensi check-in ({$status}) melalui mobile",
            (string) $pegawai->nik,
            (string) ($pegawai->name ?? $pegawai->nama),
            $pegawai->role ?? 'Pegawai',
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        return response()->json([
            'success' => true,
            'message' => 'Berhasil melakukan absensi masuk.',
            'data' => [
                'id' => $inserted,
                'tanggal' => $now->toDateString(),
                'jam_masuk' => $now->toTimeString(),
                'status' => $status,
            ]
        ]);
    }

    /**
     * Clock-Out Absensi Mobile
     */
    public function checkoutAbsensi(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $pegawai = $authUser;
        $now = now();
        $today = $now->toDateString();

        $absensi = DB::table('absensi_harian')
            ->where('pegawai_id', $pegawai->id)
            ->where('tanggal', $today)
            ->orderByDesc('id')
            ->first();

        if (! $absensi) {
            return response()->json(['success' => false, 'message' => 'Belum ada data check-in hari ini.'], 400);
        }

        DB::table('absensi_harian')->where('id', $absensi->id)->update([
            'jam_pulang' => $now->toDateTimeString(),
        ]);

        AuditLogController::record(
            'PRESENSI',
            'Absensi (Mobile)',
            'Pegawai melakukan presensi check-out pulang melalui mobile',
            (string) $pegawai->nik,
            (string) ($pegawai->name ?? $pegawai->nama),
            $pegawai->role ?? 'Pegawai',
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        return response()->json([
            'success' => true,
            'message' => 'Berhasil melakukan absensi pulang (check-out).',
            'data' => [
                'id' => $absensi->id,
                'jam_pulang' => $now->toTimeString(),
            ]
        ]);
    }

    /**
     * Data Sanksi Pegawai (dilengkapi informasi asal sanksi: Dari Pengaduan vs Di Luar Pengaduan)
     */
    public function sanksi(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $skMap = collect();
        try {
            $skMap = DB::table('sk_sanksi')->get()->keyBy('id');
        } catch (\Throwable $e) {}

        $pengaduanMap = collect();
        try {
            $pengaduanMap = DB::table('pengaduan_pegawai')
                ->select('id', 'nomor_pengaduan', 'judul')
                ->get()
                ->keyBy('id');
        } catch (\Throwable $e) {}

        $data = DB::table('sanksi')
            ->where('pegawai_id', $pegawai->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($r) use ($skMap, $pengaduanMap) {
                $arr = (array) $r;
                $skId = $arr['sk_sanksi_id'] ?? null;
                $sk = $skId ? $skMap->get($skId) : null;
                $ket = (string) ($arr['keterangan'] ?? '');

                $isDariPengaduan = ! empty($skId)
                    || ($sk && ! empty($sk->pengaduan_id))
                    || (bool) preg_match('/\bPGD-\d+/i', $ket);

                $pgRow = ($sk && ! empty($sk->pengaduan_id)) ? $pengaduanMap->get($sk->pengaduan_id) : null;
                $nomorPengaduan = $pgRow->nomor_pengaduan ?? null;
                if (! $nomorPengaduan && preg_match('/\b(PGD-[A-Za-z0-9-]+)\b/i', $ket, $m)) {
                    $nomorPengaduan = strtoupper($m[1]);
                }

                $arr['nomor_sk'] = $sk->nomor_sk ?? null;
                $arr['pengaduan_id'] = $sk->pengaduan_id ?? null;
                $arr['nomor_pengaduan'] = $nomorPengaduan;
                $arr['is_dari_pengaduan'] = $isDariPengaduan;
                $arr['sumber'] = $isDariPengaduan ? 'pengaduan' : 'non_pengaduan';
                $arr['sumber_label'] = $isDariPengaduan ? 'Dari Pengaduan' : 'Di Luar Pengaduan';

                return $arr;
            });

        return response()->json([
            'success' => true,
            'message' => 'Data sanksi berhasil diambil',
            'data' => $data,
        ]);
    }

    /**
     * Sinkronisasi SK Sanksi hasil Pengaduan ke tabel `sanksi` (SET Sanksi & Lap. Sanksi Pegawai Web)
     * tanpa membuat duplikat jika SK yang sama diperbarui.
     */
    protected function syncSkSanksiToSanksiTable(
        int $skId,
        ?string $pegawaiId,
        string $nomorSk,
        string $jenisSanksi,
        string $tingkat,
        ?string $tanggalBerlaku,
        ?string $ringkasan,
        ?string $jabatan = null,
        ?int $pengaduanId = null
    ): void {
        if (empty($pegawaiId)) {
            return;
        }

        try {
            $tglCarbon = ! empty($tanggalBerlaku) ? Carbon::parse($tanggalBerlaku) : now();
            $tglFormatted = $tglCarbon->locale('id')->isoFormat('dddd, D MMMM Y');

            $nomorPengaduan = null;
            $judulPengaduan = null;
            if ($pengaduanId) {
                $pRow = DB::table('pengaduan_pegawai')
                    ->where('id', $pengaduanId)
                    ->first(['nomor_pengaduan', 'judul']);
                if ($pRow) {
                    $nomorPengaduan = $pRow->nomor_pengaduan ?? null;
                    $judulPengaduan = $pRow->judul ?? null;
                }
            }

            $ketParts = ["SK {$nomorSk}"];
            if (! empty($jabatan) && $jabatan !== '-') {
                $ketParts[] = "Jabatan: {$jabatan}";
            }
            if (! empty($ringkasan)) {
                $cleanRingkasan = trim($ringkasan);
                if ($nomorPengaduan && ! str_contains($cleanRingkasan, $nomorPengaduan)) {
                    $cleanRingkasan .= " ({$nomorPengaduan})";
                }
                $ketParts[] = $cleanRingkasan;
            } elseif ($judulPengaduan) {
                $ketParts[] = $nomorPengaduan ? "{$judulPengaduan} ({$nomorPengaduan})" : $judulPengaduan;
            } elseif ($nomorPengaduan) {
                $ketParts[] = "Pengaduan {$nomorPengaduan}";
            }

            $keteranganText = implode(' · ', $ketParts);

            $existingSanksi = null;
            try {
                $existingSanksi = DB::table('sanksi')->where('sk_sanksi_id', $skId)->first();
            } catch (\Throwable $e) {
                // Fallback bila skema lokal minimal belum memiliki kolom sk_sanksi_id
                $existingSanksi = DB::table('sanksi')
                    ->where('pegawai_id', $pegawaiId)
                    ->where('keterangan', 'like', "SK {$nomorSk}%")
                    ->first();
            }

            $sanksiPayload = [
                'pegawai_id' => $pegawaiId,
                'jenis_sanksi' => $jenisSanksi ?: 'Sanksi Disiplin',
                'tanggal' => $tglFormatted,
                'keterangan' => $keteranganText,
                'tingkat' => $tingkat ?: 'Sedang',
            ];

            if ($existingSanksi) {
                DB::table('sanksi')->where('id', $existingSanksi->id)->update($sanksiPayload);
            } else {
                try {
                    DB::table('sanksi')->insert(array_merge($sanksiPayload, [
                        'sk_sanksi_id' => $skId,
                        'created_at' => now(),
                    ]));
                } catch (\Throwable $colErr) {
                    DB::table('sanksi')->insert(array_merge($sanksiPayload, [
                        'created_at' => now(),
                    ]));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Sinkronisasi sk_sanksi -> tabel sanksi gagal: ' . $e->getMessage());
        }
    }

    /**
     * Data SK Sanksi (Penerbitan SK oleh SDM)
     */
    public function getSkSanksi(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower((string) ($authUser->role ?? ''));
        $isPrivileged = in_array($userLevel, ['1', '2', '7'], true)
            || in_array($dbRole, ['sdm', 'admin', 'direktur', 'kspi', 'kadiv', 'kadivkategori', 'tpdpk'], true);

        $requestedNik = $request->query('nik');
        if (! $isPrivileged && ! empty($requestedNik) && (string) $requestedNik !== (string) $authUser->nik) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang melihat SK Sanksi pegawai lain.',
            ], 403);
        }

        $query = DB::table('sk_sanksi')->orderByDesc('created_at');
        if ($request->has('pengaduan_id')) {
            $query->where('pengaduan_id', $request->query('pengaduan_id'));
        }
        if ($isPrivileged) {
            if (! empty($requestedNik)) {
                $query->where('nik', $requestedNik);
            }
        } else {
            $query->where('nik', (string) $authUser->nik);
        }
        $rows = $query->get()->map(function ($r) {
            $arr = (array) $r;
            if (isset($arr['dokumen']) && is_string($arr['dokumen'])) {
                $arr['dokumen'] = json_decode($arr['dokumen'], true) ?? [];
            }
            return $arr;
        });

        // Jika pengaduan_id dicari tapi belum ada di sk_sanksi, cek fallback di pengaduan_pegawai
        if ($rows->isEmpty() && $request->has('pengaduan_id')) {
            $pId = $request->query('pengaduan_id');
            $pRow = DB::table('pengaduan_pegawai')->where('id', $pId)->first();
            $canViewFallback = $pRow && ($isPrivileged
                || (string) ($pRow->nik_pelaku ?? '') === (string) $authUser->nik
                || (string) ($pRow->nik ?? '') === (string) $authUser->nik);
            if (! $canViewFallback && $pRow && ! $isPrivileged) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: SK Sanksi pengaduan ini bukan milik Anda.',
                ], 403);
            }
            if ($canViewFallback && (!empty($pRow->nomor_surat_putusan) || (!empty($pRow->catatan_sdm) && str_contains($pRow->catatan_sdm, 'SK ')))) {
                $nomorSk = $pRow->nomor_surat_putusan;
                $jenisSanksi = $pRow->jenis_sanksi ?: 'Sanksi Disiplin';
                if (empty($nomorSk) && !empty($pRow->catatan_sdm)) {
                    if (preg_match('/SK[-A-Za-z0-9]+/i', $pRow->catatan_sdm, $m)) {
                        $nomorSk = $m[0];
                    }
                }
                $terlaporNik = $pRow->nik_pelaku ?: ($pRow->nik ?: '-');
                $terlaporNama = $pRow->pihak_terlapor ?: ($pRow->nama_pegawai ?: '-');
                $skDokumen = [];
                if (!empty($pRow->file_surat_putusan)) {
                    $skDokumen['sk'] = [$pRow->file_surat_putusan];
                }
                $synth = [
                    'id' => (int) $pId,
                    'nomor_sk' => $nomorSk ?: ('SK-' . date('Ym') . '-' . $pId),
                    'pengaduan_id' => (int) $pId,
                    'pegawai_id' => $pRow->executor_id ?? null,
                    'nik' => $terlaporNik,
                    'nama_pegawai' => $terlaporNama,
                    'jenis_sanksi' => $jenisSanksi,
                    'tingkat' => 'Sedang',
                    'jabatan_lama' => $pRow->jabatan_pelaku ?: null,
                    'jabatan_baru' => null,
                    'golongan_lama' => $pRow->golongan ?: null,
                    'golongan_baru' => null,
                    'nominal_penurunan_gaji' => 0,
                    'tanggal_berlaku' => $pRow->tanggal_surat_putusan ?: ($pRow->updated_at ?: now()->toIso8601String()),
                    'ringkasan_pelanggaran' => $pRow->catatan_sdm ?: $pRow->judul,
                    'validasi_lisan_dirut' => false,
                    'disetujui_oleh' => 'Direktur Utama',
                    'tanggal_persetujuan_dirut' => null,
                    'dokumen' => $skDokumen,
                    'diterbitkan_oleh' => 'Bagian SDM',
                    'created_at' => $pRow->updated_at ?: now()->toIso8601String(),
                ];
                $rows = collect([$synth]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => $rows,
        ]);
    }

    public function storeSkSanksi(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower((string) ($authUser->role ?? ''));
        $canIssueSk = ($userLevel === '1') || in_array($dbRole, ['sdm', 'admin', 'direktur', 'kspi'], true);
        if (! $canIssueSk) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang menerbitkan SK Sanksi.',
            ], 403);
        }

        $request->validate([
            'nik' => 'nullable|string|max:50',
            'nama_pegawai' => 'nullable|string|max:150',
            'jenis_sanksi' => 'nullable|string|max:150',
            'tingkat' => 'nullable|string|max:50',
            'nominal_penurunan_gaji' => 'nullable|integer|min:0',
            'tanggal_berlaku' => 'nullable|date',
        ]);

        $now = now();
        $dokumen = $request->input('dokumen');
        if (is_array($dokumen)) {
            $dokumen = json_encode($dokumen);
        } elseif (empty($dokumen)) {
            $dokumen = json_encode([]);
        }

        $nik = trim((string) ($request->input('nik') ?: '-'));
        $pegawaiId = $request->input('pegawai_id');
        if (! is_string($pegawaiId) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim($pegawaiId))) {
            $pegawaiId = null;
            if ($nik !== '' && $nik !== '-') {
                $pegawaiId = DB::table('pegawai')->where('nik', $nik)->value('id');
            }
        } else {
            $pegawaiId = trim($pegawaiId);
        }

        $pengaduanId = $request->filled('pengaduan_id') ? (int) $request->input('pengaduan_id') : null;
        $nomorSk = $request->input('nomor_sk') ?: ('SK-' . date('Ym') . '-' . strtoupper(bin2hex(random_bytes(2))));

        $payload = [
            'pengaduan_id' => $pengaduanId,
            'pegawai_id' => $pegawaiId,
            'nik' => $nik,
            'nama_pegawai' => $request->input('nama_pegawai') ?: '-',
            'jenis_sanksi' => $request->input('jenis_sanksi') ?: 'Sanksi Disiplin',
            'tingkat' => $request->input('tingkat') ?: 'Sedang',
            'jabatan_lama' => $request->input('jabatan_lama'),
            'jabatan_baru' => $request->input('jabatan_baru'),
            'golongan_lama' => $request->input('golongan_lama'),
            'golongan_baru' => $request->input('golongan_baru'),
            'nominal_penurunan_gaji' => (int) ($request->input('nominal_penurunan_gaji') ?? 0),
            'tanggal_berlaku' => $request->input('tanggal_berlaku') ?: $now->toDateString(),
            'ringkasan_pelanggaran' => $request->input('ringkasan_pelanggaran'),
            'validasi_lisan_dirut' => (bool) ($request->input('validasi_lisan_dirut') ?? false),
            'disetujui_oleh' => $request->input('disetujui_oleh') ?: 'Direktur Utama',
            'dokumen' => $dokumen,
            'diterbitkan_oleh' => $request->input('diterbitkan_oleh') ?: ($authUser->name ?? 'Bagian SDM'),
        ];

        $existingSk = $pengaduanId ? DB::table('sk_sanksi')->where('pengaduan_id', $pengaduanId)->first() : null;
        if ($existingSk) {
            DB::table('sk_sanksi')->where('id', $existingSk->id)->update(array_merge([
                'nomor_sk' => $nomorSk,
            ], $payload));
            $id = $existingSk->id;
        } else {
            $id = DB::table('sk_sanksi')->insertGetId(array_merge([
                'nomor_sk' => $nomorSk,
                'created_at' => $now,
            ], $payload));
        }

        // Otomatis tembuskan SK Sanksi ke tabel `sanksi` (SET Sanksi & Lap. Sanksi Pegawai Web)
        $resolvedPegId = $pegawaiId;
        if (empty($resolvedPegId) && ! empty($payload['nama_pegawai']) && $payload['nama_pegawai'] !== '-') {
            $resolvedPegId = DB::table('pegawai')->where('name', 'ilike', '%' . trim($payload['nama_pegawai']) . '%')->value('id');
        }
        $this->syncSkSanksiToSanksiTable(
            (int) $id,
            $resolvedPegId,
            $nomorSk,
            (string) $payload['jenis_sanksi'],
            (string) $payload['tingkat'],
            (string) $payload['tanggal_berlaku'],
            $payload['ringkasan_pelanggaran'] ? (string) $payload['ringkasan_pelanggaran'] : null,
            $payload['jabatan_lama'] ? (string) $payload['jabatan_lama'] : null,
            $pengaduanId
        );

        return response()->json([
            'success' => true,
            'message' => 'SK Sanksi berhasil disimpan ke database',
            'data' => ['id' => $id],
        ]);
    }

    /**
     * Data Prestasi Pegawai
     */
    public function prestasi(Request $request)
    {
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $data = DB::table('prestasi')
            ->where('pegawai_id', $pegawai->id)
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get()
            ->map(function ($r) {
                $arr = (array) $r;
                $cleanDesc = $arr['keterangan'] ?? '-';
                $meta = null;
                if (! empty($arr['keterangan']) && str_starts_with(trim($arr['keterangan']), '{')) {
                    $dec = json_decode($arr['keterangan'], true);
                    if (is_array($dec)) {
                        $meta = $dec;
                        if (! empty($dec['desc'])) {
                            $cleanDesc = $dec['desc'];
                        } elseif (! empty($dec['karya'])) {
                            $cleanDesc = 'Karya: ' . $dec['karya'];
                        }
                    }
                }
                $arr['keterangan_bersih'] = $cleanDesc;
                $arr['meta'] = $meta;
                return $arr;
            });

        return response()->json([
            'success' => true,
            'message' => 'Data prestasi berhasil diambil',
            'data' => $data,
        ]);
    }

    protected function isCutiApprover($user): bool
    {
        if (! $user) {
            return false;
        }

        $userLevel = (string) ($user->userlevel ?? $user->role ?? '5');
        $dbRole = strtolower(trim((string) ($user->role ?? '')));
        $jabatan = strtolower(trim((string) ($user->jabatan ?? '')));
        $nik = trim((string) ($user->nik ?? ''));
        $nama = strtolower(trim((string) ($user->name ?? $user->nama ?? '')));

        return in_array($userLevel, ['1', '7'], true)
            || in_array($dbRole, ['sdm', 'admin', 'direktur', 'dirut'], true)
            || $nik === '1711254'
            || str_contains($nama, 'heddy kelana')
            || str_contains($jabatan, 'direktur utama');
    }

    protected function getBulanRomawi(int $bulan): string
    {
        $romawi = [
            1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV',
            5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII',
            9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII',
        ];
        return $romawi[$bulan] ?? 'I';
    }

    protected function normalizeCutiStatus(?string $status): string
    {
        $upper = strtoupper(trim((string) $status));
        return match ($upper) {
            'DISETUJUI', 'APPROVED' => 'DISETUJUI',
            'DITOLAK', 'REJECTED' => 'DITOLAK',
            default => 'PENDING',
        };
    }

    protected function formatCutiRow(object $row): array
    {
        $baseNama = trim((string) ($row->nama_lengkap ?? $row->nama_pegawai ?? 'Pegawai'));
        $gelar = trim((string) ($row->gelar ?? ''));
        $namaLengkap = ($gelar !== '' && ! str_ends_with($baseNama, $gelar))
            ? trim($baseNama . ', ' . $gelar)
            : $baseNama;

        $tglMulai = ! empty($row->tanggal_mulai)
            ? Carbon::parse($row->tanggal_mulai)
            : Carbon::parse($row->created_at ?? now());
        $tglSelesai = ! empty($row->tanggal_selesai)
            ? Carbon::parse($row->tanggal_selesai)
            : (clone $tglMulai);
        $durasi = max(1, (int) $tglMulai->diffInDays($tglSelesai) + 1);

        $noSurat = ! empty($row->no_surat)
            ? (string) $row->no_surat
            : ('850/' . sprintf('%03d', (int) ($row->id ?? 0)) . '/SDM/' . $this->getBulanRomawi($tglMulai->month) . '/' . $tglMulai->year);

        $alamat = trim((string) ($row->alamat_cuti ?? ''));
        if ($alamat === '' || $alamat === '-') {
            $alamat = trim((string) ($row->peg_alamat ?? '')) ?: 'Indramayu';
        }

        $noTelp = trim((string) ($row->no_telp ?? ''));
        if ($noTelp === '' || $noTelp === '-') {
            $noTelp = trim((string) ($row->peg_telp ?? '')) ?: '-';
        }

        return [
            'id' => (int) $row->id,
            'pegawai_id' => (string) ($row->pegawai_id ?? ''),
            'nik' => (string) ($row->pegawai_nik ?? $row->nik ?? '-'),
            'nama_pegawai' => $namaLengkap,
            'nama' => $namaLengkap,
            'unit_kerja' => (string) ($row->unit_kerja ?? 'Kantor Pusat'),
            'jabatan' => (string) ($row->jabatan ?? 'Staf'),
            'golongan' => (string) ($row->golongan ?? 'PT'),
            'jenis' => (string) ($row->jenis ?? 'Cuti Tahunan'),
            'no_surat' => $noSurat,
            'tanggal_mulai' => $tglMulai->format('Y-m-d'),
            'tanggal_selesai' => $tglSelesai->format('Y-m-d'),
            'durasi_hari' => $durasi,
            'alasan' => (string) ($row->alasan ?? '-'),
            'alamat_cuti' => $alamat,
            'no_telp' => $noTelp,
            'status' => $this->normalizeCutiStatus($row->status ?? 'PENDING'),
            'diputuskan_oleh' => $row->diputuskan_oleh ?: null,
            'catatan_approver' => $row->catatan_approver ?: null,
            'tanggal_surat' => Carbon::parse($row->created_at ?? now())->format('Y-m-d'),
            'created_at' => (string) ($row->created_at ?? now()->toIso8601String()),
        ];
    }

    protected function buildCutiSummary($rows, int $quotaYear): array
    {
        $collection = collect($rows);
        $cutiTahunanTerpakai = 0;

        foreach ($collection as $item) {
            if (($item['status'] ?? '') !== 'DISETUJUI') {
                continue;
            }
            $jenisLower = strtolower((string) ($item['jenis'] ?? ''));
            if (! (str_contains($jenisLower, 'tahunan') || $jenisLower === 'cuti')) {
                continue;
            }
            $itemYear = ! empty($item['tanggal_mulai'])
                ? Carbon::parse($item['tanggal_mulai'])->year
                : $quotaYear;
            if ($itemYear === $quotaYear) {
                $cutiTahunanTerpakai += (int) ($item['durasi_hari'] ?? 0);
            }
        }

        $kuotaTahunan = 12;
        return [
            'tahun' => $quotaYear,
            'kuota_tahunan' => $kuotaTahunan,
            'cuti_tahunan_terpakai' => $cutiTahunanTerpakai,
            'sisa_cuti_tahunan' => max(0, $kuotaTahunan - $cutiTahunanTerpakai),
            'total_pengajuan' => $collection->count(),
            'pending' => $collection->where('status', 'PENDING')->count(),
            'disetujui' => $collection->where('status', 'DISETUJUI')->count(),
            'ditolak' => $collection->where('status', 'DITOLAK')->count(),
        ];
    }

    /**
     * Data Pengajuan Cuti
     */
    public function getCuti(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        $isApprover = $this->isCutiApprover($authUser);

        $tahunParam = $request->query('tahun');
        $tahun = (is_numeric($tahunParam) && (int) $tahunParam > 0) ? (int) $tahunParam : null;
        $quotaYear = $tahun ?? now()->year;

        $statusParam = strtoupper(trim((string) $request->query('status', 'all')));
        if ($statusParam === 'MENUNGGU') {
            $statusParam = 'PENDING';
        }
        $statusFilter = in_array($statusParam, ['PENDING', 'DISETUJUI', 'DITOLAK'], true) ? $statusParam : 'all';

        $requestAll = $request->query('all') === '1' || $request->query('scope') === 'all';

        if ($requestAll && $isApprover) {
            $query = DB::table('pengajuan_cuti')
                ->leftJoin('pegawai', 'pengajuan_cuti.pegawai_id', '=', 'pegawai.id')
                ->select(
                    'pengajuan_cuti.*',
                    'pegawai.nik as pegawai_nik',
                    'pegawai.name as nama_lengkap',
                    'pegawai.gelar',
                    'pegawai.unit_kerja',
                    'pegawai.jabatan',
                    'pegawai.golongan',
                    'pegawai.alamat as peg_alamat',
                    'pegawai.no_telp as peg_telp'
                )
                ->orderByDesc('pengajuan_cuti.created_at')
                ->orderByDesc('pengajuan_cuti.id');

            if ($tahun !== null) {
                $query->where(function ($q) use ($tahun) {
                    $q->whereYear('pengajuan_cuti.tanggal_mulai', $tahun)
                      ->orWhereYear('pengajuan_cuti.created_at', $tahun);
                });
            }

            if ($statusFilter !== 'all') {
                $query->whereRaw('UPPER(pengajuan_cuti.status) = ?', [$statusFilter]);
            }

            $formatted = $query->get()->map(fn ($row) => $this->formatCutiRow($row))->values();

            return response()->json([
                'success' => true,
                'message' => 'Seluruh data pengajuan cuti berhasil diambil',
                'data' => $formatted,
                'meta' => [
                    'scope' => 'all',
                    'summary' => $this->buildCutiSummary($formatted, $quotaYear),
                    'pejabat_ttd' => PejabatTtdController::getTtd('gaji'),
                ],
            ]);
        }

        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $personalBaseQuery = DB::table('pengajuan_cuti')
            ->leftJoin('pegawai', 'pengajuan_cuti.pegawai_id', '=', 'pegawai.id')
            ->select(
                'pengajuan_cuti.*',
                'pegawai.nik as pegawai_nik',
                'pegawai.name as nama_lengkap',
                'pegawai.gelar',
                'pegawai.unit_kerja',
                'pegawai.jabatan',
                'pegawai.golongan',
                'pegawai.alamat as peg_alamat',
                'pegawai.no_telp as peg_telp'
            )
            ->where(function ($q) use ($pegawai) {
                $q->where('pengajuan_cuti.pegawai_id', $pegawai->id);
                if (! empty($pegawai->nik)) {
                    $q->orWhere('pegawai.nik', (string) $pegawai->nik);
                }
            })
            ->orderByDesc('pengajuan_cuti.created_at')
            ->orderByDesc('pengajuan_cuti.id');

        $allPersonalRows = (clone $personalBaseQuery)->get()->map(fn ($row) => $this->formatCutiRow($row));

        if ($tahun !== null) {
            $personalBaseQuery->where(function ($q) use ($tahun) {
                $q->whereYear('pengajuan_cuti.tanggal_mulai', $tahun)
                  ->orWhereYear('pengajuan_cuti.created_at', $tahun);
            });
        }

        if ($statusFilter !== 'all') {
            $personalBaseQuery->whereRaw('UPPER(pengajuan_cuti.status) = ?', [$statusFilter]);
        }

        $formatted = $personalBaseQuery->get()->map(fn ($row) => $this->formatCutiRow($row))->values();

        return response()->json([
            'success' => true,
            'message' => 'Data pengajuan cuti berhasil diambil',
            'data' => $formatted,
            'meta' => [
                'scope' => 'personal',
                'summary' => $this->buildCutiSummary($allPersonalRows, $quotaYear),
                'pejabat_ttd' => PejabatTtdController::getTtd('gaji'),
            ],
        ]);
    }

    /**
     * Detail Resmi Surat Izin Cuti (Format Kop Dinas & Pejabat Penandatangan).
     */
    public function getCutiSurat(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $isApprover = $this->isCutiApprover($authUser);
        $cuti = null;
        $isLegacy = str_starts_with((string) $id, 'p-');

        if ($isLegacy) {
            $prestasiId = substr((string) $id, 2);
            $row = DB::table('prestasi')
                ->leftJoin('pegawai', 'prestasi.pegawai_id', '=', 'pegawai.id')
                ->where('prestasi.id', $prestasiId)
                ->select(
                    'prestasi.*',
                    'pegawai.nik as pegawai_nik',
                    'pegawai.name as nama_lengkap',
                    'pegawai.gelar',
                    'pegawai.unit_kerja',
                    'pegawai.jabatan',
                    'pegawai.golongan',
                    'pegawai.no_telp',
                    'pegawai.alamat'
                )
                ->first();

            if ($row) {
                if (! $isApprover && (string) ($row->pegawai_id ?? '') !== (string) $authUser->id && (string) ($row->pegawai_nik ?? '') !== (string) $authUser->nik) {
                    return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
                }

                $bln = (int) ($row->bulan ?? 1);
                $thn = (int) ($row->tahun ?? now()->year);
                $tglMulai = Carbon::create($thn, $bln, 1);
                $durasi = max(1, (int) ($row->cuti ?? 1));
                $tglSelesai = (clone $tglMulai)->addDays($durasi - 1);
                $namaLengkap = trim(($row->nama_lengkap ?? 'Pegawai') . ($row->gelar ? ', ' . $row->gelar : ''));

                $cuti = [
                    'id' => $id,
                    'no_surat' => '850/P-' . $row->id . '/SDM/' . $this->getBulanRomawi($bln) . '/' . $thn,
                    'pegawai_id' => (string) ($row->pegawai_id ?? ''),
                    'nik' => $row->pegawai_nik ?? '-',
                    'nama_pegawai' => $namaLengkap,
                    'nama' => $namaLengkap,
                    'unit_kerja' => $row->unit_kerja ?? 'Kantor Pusat',
                    'jabatan' => $row->jabatan ?? 'Staf',
                    'golongan' => $row->golongan ?? 'PT',
                    'jenis' => 'Cuti Tahunan',
                    'tanggal_mulai' => $tglMulai->format('Y-m-d'),
                    'tanggal_selesai' => $tglSelesai->format('Y-m-d'),
                    'durasi_hari' => $durasi,
                    'alasan' => 'Keperluan pribadi / keluarga',
                    'alamat_cuti' => $row->alamat ?? 'Indramayu',
                    'no_telp' => $row->no_telp ?? '-',
                    'status' => 'DISETUJUI',
                    'diputuskan_oleh' => 'Heddy Kelana, S.H.',
                    'catatan_approver' => null,
                    'tanggal_surat' => (clone $tglMulai)->subDays(3)->format('Y-m-d'),
                ];
            }
        } else {
            $row = DB::table('pengajuan_cuti')
                ->leftJoin('pegawai', 'pengajuan_cuti.pegawai_id', '=', 'pegawai.id')
                ->where('pengajuan_cuti.id', $id)
                ->select(
                    'pengajuan_cuti.*',
                    'pegawai.nik as pegawai_nik',
                    'pegawai.name as nama_lengkap',
                    'pegawai.gelar',
                    'pegawai.unit_kerja',
                    'pegawai.jabatan',
                    'pegawai.golongan',
                    'pegawai.no_telp as peg_telp',
                    'pegawai.alamat as peg_alamat'
                )
                ->first();

            if ($row) {
                if (! $isApprover && (string) ($row->pegawai_id ?? '') !== (string) $authUser->id && (string) ($row->pegawai_nik ?? '') !== (string) $authUser->nik) {
                    return response()->json(['success' => false, 'message' => 'Akses ditolak: Anda tidak berhak melihat surat cuti pegawai lain.'], 403);
                }
                $cuti = $this->formatCutiRow($row);
            }
        }

        if (! $cuti) {
            return response()->json(['success' => false, 'message' => 'Data surat cuti tidak ditemukan.'], 404);
        }

        $cuti['pejabat_ttd'] = PejabatTtdController::getTtd('gaji');

        return response()->json([
            'success' => true,
            'message' => 'Data surat izin cuti berhasil diambil.',
            'data' => $cuti,
        ]);
    }

    /**
     * Update Status Pengajuan Cuti (Approval / Reject oleh SDM atau Direktur)
     */
    public function updateCutiStatus(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        if (! $this->isCutiApprover($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Anda tidak memiliki wewenang menyetujui cuti.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|string',
            'catatan_approver' => 'nullable|string|max:500',
            'catatan' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $cutiRow = DB::table('pengajuan_cuti')
            ->leftJoin('pegawai', 'pengajuan_cuti.pegawai_id', '=', 'pegawai.id')
            ->where('pengajuan_cuti.id', $id)
            ->select(
                'pengajuan_cuti.*',
                'pegawai.nik as pegawai_nik',
                'pegawai.name as nama_lengkap',
                'pegawai.id as peg_uuid'
            )
            ->first();

        if (! $cutiRow) {
            return response()->json(['success' => false, 'message' => 'Pengajuan cuti tidak ditemukan.'], 404);
        }

        $normalizedStatus = $this->normalizeCutiStatus($request->input('status'));
        $approverName = trim((string) ($authUser->name ?? $authUser->nama ?? 'Bagian SDM'));
        $catatan = $request->input('catatan_approver', $request->input('catatan'));

        $updateData = [
            'status' => $normalizedStatus,
            'diputuskan_oleh' => $approverName,
            'updated_at' => now(),
        ];

        if ($request->has('catatan_approver') || $request->has('catatan')) {
            $updateData['catatan_approver'] = $catatan !== null ? trim((string) $catatan) : null;
        }

        if ($normalizedStatus === 'DISETUJUI' && empty($cutiRow->no_surat)) {
            $tgl = ! empty($cutiRow->tanggal_mulai) ? Carbon::parse($cutiRow->tanggal_mulai) : now();
            $updateData['no_surat'] = '850/' . sprintf('%03d', (int) $id) . '/SDM/' . $this->getBulanRomawi($tgl->month) . '/' . $tgl->year;
        }

        DB::table('pengajuan_cuti')->where('id', $id)->update($updateData);

        $statusIcon = $normalizedStatus === 'DISETUJUI' ? '✅' : ($normalizedStatus === 'DITOLAK' ? '❌' : '⏳');
        $statusLabel = $normalizedStatus === 'DISETUJUI' ? 'Disetujui' : ($normalizedStatus === 'DITOLAK' ? 'Ditolak' : 'Diproses');
        $catatanText = ! empty($updateData['catatan_approver']) ? " Catatan: {$updateData['catatan_approver']}" : '';
        $tglMulaiFmt = ! empty($cutiRow->tanggal_mulai) ? Carbon::parse($cutiRow->tanggal_mulai)->format('d/m/Y') : '-';
        $tglSelesaiFmt = ! empty($cutiRow->tanggal_selesai) ? Carbon::parse($cutiRow->tanggal_selesai)->format('d/m/Y') : '-';
        $pesanNotif = "Pengajuan {$cutiRow->jenis} ({$tglMulaiFmt} s/d {$tglSelesaiFmt}) Anda telah {$statusLabel} oleh {$approverName}.{$catatanText}";

        $targetPegawaiId = $cutiRow->peg_uuid ?: $cutiRow->pegawai_id;
        $notifTitle = "Pengajuan Cuti {$statusLabel} {$statusIcon}";

        if (! empty($cutiRow->pegawai_nik) && class_exists(OneSignalService::class)) {
            // OneSignalService::kirimNotifikasiPegawai sekaligus mencatat ke tabel `notifikasi`
            try {
                OneSignalService::kirimNotifikasiPegawai(
                    (string) $cutiRow->pegawai_nik,
                    $notifTitle,
                    $pesanNotif,
                    ['type' => 'cuti', 'id' => (string) $id, 'status' => $normalizedStatus]
                );
            } catch (\Throwable $e) {
                Log::warning('ApiPegawaiController updateCutiStatus OneSignal failed: ' . $e->getMessage());
            }
        } elseif (! empty($targetPegawaiId)) {
            try {
                DB::table('notifikasi')->insert([
                    'untuk_pegawai_id' => $targetPegawaiId,
                    'judul' => $notifTitle,
                    'pesan' => $pesanNotif,
                    'dibaca' => false,
                    'waktu' => now(),
                    'created_at' => now(),
                ]);
            } catch (\Throwable $e) {
                Log::warning('ApiPegawaiController updateCutiStatus insert notifikasi failed: ' . $e->getMessage());
            }
        }

        AuditLogController::record(
            'APPROVE',
            'Cuti (Mobile)',
            "Memperbarui status pengajuan cuti ID #{$id} menjadi {$normalizedStatus} melalui mobile.{$catatanText}",
            (string) $authUser->nik,
            $approverName,
            $authUser->role ?? 'SDM',
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        $updatedRow = DB::table('pengajuan_cuti')
            ->leftJoin('pegawai', 'pengajuan_cuti.pegawai_id', '=', 'pegawai.id')
            ->where('pengajuan_cuti.id', $id)
            ->select(
                'pengajuan_cuti.*',
                'pegawai.nik as pegawai_nik',
                'pegawai.name as nama_lengkap',
                'pegawai.gelar',
                'pegawai.unit_kerja',
                'pegawai.jabatan',
                'pegawai.golongan',
                'pegawai.alamat as peg_alamat',
                'pegawai.no_telp as peg_telp'
            )
            ->first();

        return response()->json([
            'success' => true,
            'message' => "Pengajuan cuti berhasil diubah menjadi {$normalizedStatus}.",
            'data' => $updatedRow ? $this->formatCutiRow($updatedRow) : ['id' => (int) $id, 'status' => $normalizedStatus],
        ]);
    }

    /**
     * Submit Pengajuan Cuti (selaras dengan CutiController::store pada Web)
     */
    public function storeCuti(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $payload = [
            'nik' => $request->input('pegawai_nik', $request->input('nik', $authUser->nik)),
            'jenis' => $request->input('jenis', $request->input('jenis_cuti')),
            'tanggal_mulai' => $request->input('tanggal_mulai', $request->input('tgl_mulai')),
            'tanggal_selesai' => $request->input('tanggal_selesai', $request->input('tgl_selesai')),
            'alasan' => $request->input('alasan'),
            'alamat_cuti' => $request->input('alamat_cuti'),
            'no_telp' => $request->input('no_telp'),
        ];

        $validator = Validator::make($payload, [
            'nik' => 'required|string',
            'jenis' => 'required|string|max:100',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date|after_or_equal:tanggal_mulai',
            'alasan' => 'required|string|max:500',
            'alamat_cuti' => 'nullable|string|max:255',
            'no_telp' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $targetNik = trim((string) $payload['nik']);
        $isApprover = $this->isCutiApprover($authUser);

        if (! $isApprover && $targetNik !== (string) $authUser->nik) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang mengajukan cuti untuk pegawai lain.',
            ], 403);
        }

        $pegawai = ($targetNik !== (string) $authUser->nik)
            ? DB::table('pegawai')->where('nik', $targetNik)->first()
            : $authUser;

        if (! $pegawai) {
            return response()->json(['success' => false, 'message' => 'Pegawai dengan NIK tersebut tidak ditemukan.'], 404);
        }

        $tglMulai = Carbon::parse($payload['tanggal_mulai']);
        $tglSelesai = Carbon::parse($payload['tanggal_selesai']);
        $requestedDays = $tglMulai->diffInDays($tglSelesai) + 1;
        $jenisNormalized = strtolower(trim((string) $payload['jenis']));

        if (str_contains($jenisNormalized, 'tahunan') && $requestedDays > 12) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan Cuti Tahunan melebihi batas kuota tahunan (maksimal 12 hari).',
            ], 422);
        }

        $autoApprove = $isApprover && $request->boolean('auto_approve');
        $status = $autoApprove ? 'DISETUJUI' : 'PENDING';
        $diputuskanOleh = $autoApprove ? trim((string) ($authUser->name ?? $authUser->nama ?? 'Bagian SDM')) : null;
        $now = now();

        $txResult = DB::transaction(function () use ($pegawai, $payload, $tglMulai, $requestedDays, $jenisNormalized, $status, $diputuskanOleh, $now) {
            if (str_contains($jenisNormalized, 'tahunan')) {
                $tahun = $tglMulai->year;
                $existingCuti = DB::table('pengajuan_cuti')
                    ->where('pegawai_id', $pegawai->id)
                    ->whereIn('status', ['PENDING', 'DISETUJUI'])
                    ->whereRaw('LOWER(jenis) LIKE ?', ['%tahunan%'])
                    ->get(['tanggal_mulai', 'tanggal_selesai']);
                $usedDays = 0;
                foreach ($existingCuti as $row) {
                    try {
                        $s = Carbon::parse($row->tanggal_mulai);
                        $e = Carbon::parse($row->tanggal_selesai);
                        if ($s->year === $tahun || $e->year === $tahun) {
                            $usedDays += $s->diffInDays($e) + 1;
                        }
                    } catch (\Throwable $ex) {}
                }
                if (($usedDays + $requestedDays) > 12) {
                    return ['error' => "Kuota Cuti Tahunan tahun {$tahun} tidak mencukupi (terpakai {$usedDays} dari 12 hari)."];
                }
            }

            $nextNum = DB::table('pengajuan_cuti')->count() + 1;
            $noSurat = '850/' . sprintf('%03d', $nextNum) . '/SDM/' . $this->getBulanRomawi($tglMulai->month) . '/' . $tglMulai->year;

            $id = DB::table('pengajuan_cuti')->insertGetId([
                'pegawai_id' => $pegawai->id,
                'nama_pegawai' => $pegawai->name,
                'jenis' => trim((string) $payload['jenis']),
                'no_surat' => $noSurat,
                'tanggal_mulai' => $payload['tanggal_mulai'],
                'tanggal_selesai' => $payload['tanggal_selesai'],
                'alasan' => trim((string) $payload['alasan']),
                'alamat_cuti' => trim((string) ($payload['alamat_cuti'] ?? '')) ?: ($pegawai->alamat ?? null),
                'no_telp' => trim((string) ($payload['no_telp'] ?? '')) ?: ($pegawai->no_telp ?? null),
                'status' => $status,
                'diputuskan_oleh' => $diputuskanOleh,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return ['id' => $id];
        });

        if (! empty($txResult['error'])) {
            return response()->json([
                'success' => false,
                'message' => $txResult['error'],
            ], 422);
        }

        $id = $txResult['id'];

        AuditLogController::record(
            'CREATE',
            'Cuti (Mobile)',
            "Pegawai mengajukan {$payload['jenis']} ({$payload['tanggal_mulai']} s/d {$payload['tanggal_selesai']}) melalui mobile",
            (string) $pegawai->nik,
            (string) ($pegawai->name ?? $pegawai->nama ?? 'Pegawai'),
            $pegawai->role ?? 'Pegawai',
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        if ($status === 'PENDING' && class_exists(OneSignalService::class)) {
            try {
                OneSignalService::kirimNotifikasiRole(
                    ['sdm', 'admin'],
                    'Permohonan Cuti Baru 📋',
                    "Pegawai {$pegawai->name} ({$pegawai->nik}) mengajukan {$payload['jenis']}.",
                    ['type' => 'cuti', 'id' => (string) $id]
                );
            } catch (\Throwable $e) {
                Log::warning('ApiPegawaiController storeCuti OneSignal failed: ' . $e->getMessage());
            }
        }

        $createdRow = DB::table('pengajuan_cuti')
            ->leftJoin('pegawai', 'pengajuan_cuti.pegawai_id', '=', 'pegawai.id')
            ->where('pengajuan_cuti.id', $id)
            ->select(
                'pengajuan_cuti.*',
                'pegawai.nik as pegawai_nik',
                'pegawai.name as nama_lengkap',
                'pegawai.gelar',
                'pegawai.unit_kerja',
                'pegawai.jabatan',
                'pegawai.golongan',
                'pegawai.alamat as peg_alamat',
                'pegawai.no_telp as peg_telp'
            )
            ->first();

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan cuti berhasil dikirim.',
            'data' => $createdRow ? $this->formatCutiRow($createdRow) : ['id' => (int) $id, 'no_surat' => $noSurat, 'status' => $status],
        ]);
    }

    /**
     * Get Riwayat Lembur Pegawai (dari Prestasi SDM, Tabel Lembur, & Payroll)
     */
    public function getLembur(Request $request)
    {
        $start = microtime(true);
        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $tPeg = round((microtime(true) - $start) * 1000, 2);
        $cacheKey = "api_lembur_{$pegawai->id}";
        $isHit = Cache::has($cacheKey);
        $finalData = Cache::remember($cacheKey, 60, function () use ($pegawai) {
            $bulanNames = [
                1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
            ];

            $allItems = collect();

            // 1. Ambil dari Prestasi (Prioritas tertinggi: input manual SDM)
            try {
                $prestasiRows = DB::table('prestasi')
                    ->where('pegawai_id', $pegawai->id)
                    ->orderByDesc('tanggal')
                    ->orderByDesc('id')
                    ->get();

                foreach ($prestasiRows as $r) {
                    $meta = json_decode($r->keterangan ?? '{}', true) ?: [];
                    $jam = (float) ($meta['jam_lembur'] ?? 0);
                    $nominal = (int) ($meta['nominal_lembur'] ?? round($jam * \App\Http\Controllers\PrestasiController::RATE_LEMBUR_PER_JAM));

                    if ($jam > 0 || $nominal > 0) {
                        $bName = '-';
                        if (!empty($r->tanggal)) {
                            $t = strtotime($r->tanggal);
                            if ($t) {
                                $m = (int) date('n', $t);
                                $y = date('Y', $t);
                                $bName = ($bulanNames[$m] ?? date('F', $t)) . " $y";
                            }
                        }

                        $allItems->push([
                            'id' => $r->id,
                            'bulan' => $bName,
                            'jam_lembur' => $jam,
                            'uang_lembur' => $nominal,
                            'tanggal' => $r->tanggal,
                            'keterangan' => $meta['desc'] ?? ($r->judul ?? 'Lembur Prestasi Kerja'),
                            'source' => 'prestasi',
                            'created_at' => $r->created_at,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Api getLembur prestasi failed: ' . $e->getMessage());
            }

            // 2. Ambil dari tabel lembur
            try {
                $lemburRows = DB::table('lembur')
                    ->where('pegawai_id', $pegawai->id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->get();

                foreach ($lemburRows as $r) {
                    $allItems->push([
                        'id' => $r->id,
                        'bulan' => $r->bulan ?? '-',
                        'jam_lembur' => (float) ($r->jam_lembur ?? 0),
                        'uang_lembur' => (int) ($r->uang_lembur ?? 0),
                        'tanggal' => $r->created_at ? date('Y-m-d', strtotime($r->created_at)) : null,
                        'keterangan' => 'Uang Lembur Pegawai',
                        'source' => 'lembur',
                        'created_at' => $r->created_at,
                    ]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Api getLembur lembur table failed: ' . $e->getMessage());
            }

            // 3. Fallback dari tabel payroll
            try {
                $payrollRows = DB::table('payroll')
                    ->where('pegawai_id', $pegawai->id)
                    ->whereIn(DB::raw('LOWER(status)'), ['terbit', 'diterbitkan'])
                    ->where('lembur', '>', 0)
                    ->orderByDesc('tahun')
                    ->orderByDesc('bulan')
                    ->get();

                foreach ($payrollRows as $r) {
                    $bName = $bulanNames[(int) $r->bulan] ?? ('Bulan ' . $r->bulan);
                    $periode = $r->periode ?? "$bName {$r->tahun}";
                    $uang = (int) $r->lembur;
                    $jam = round($uang / \App\Http\Controllers\PrestasiController::RATE_LEMBUR_PER_JAM, 1);

                    $allItems->push([
                        'id' => $r->id,
                        'bulan' => $periode,
                        'jam_lembur' => $jam,
                        'uang_lembur' => $uang,
                        'tanggal' => null,
                        'keterangan' => "Payroll $periode",
                        'source' => 'payroll',
                        'created_at' => $r->created_at ?? null,
                    ]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Api getLembur payroll failed: ' . $e->getMessage());
            }

            $normalizeBulan = function ($str) {
                if (!$str || $str === '-') return '-';
                $en = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
                $id = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
                return trim(str_ireplace($en, $id, (string) $str));
            };

            // Urutkan terbaru terlebih dulu & prioritaskan prestasi -> lembur -> payroll per bulan
            $sourceRank = ['prestasi' => 0, 'lembur' => 1, 'payroll' => 2];
            return $allItems->map(function ($item) use ($normalizeBulan, $sourceRank) {
                $item['bulan'] = $normalizeBulan($item['bulan']);
                $fallbackYear = ! empty($item['created_at']) ? (int) date('Y', strtotime((string) $item['created_at'])) : 0;
                $fallbackMonth = ! empty($item['created_at']) ? (int) date('n', strtotime((string) $item['created_at'])) : 0;
                [$y, $m] = $this->parsePeriodeYearMonth($item['bulan'], $fallbackYear, $fallbackMonth);
                $item['_sort_y'] = $y;
                $item['_sort_m'] = $m;
                $item['_sort_rank'] = $sourceRank[$item['source'] ?? 'payroll'] ?? 2;
                return $item;
            })->sort(function ($a, $b) {
                return [$b['_sort_y'], $b['_sort_m'], $a['_sort_rank'], (int) ($b['id'] ?? 0)]
                    <=> [$a['_sort_y'], $a['_sort_m'], $b['_sort_rank'], (int) ($a['id'] ?? 0)];
            })->unique(function ($item) {
                return strtolower(trim((string) $item['bulan']));
            })->map(function ($item) {
                unset($item['_sort_y'], $item['_sort_m'], $item['_sort_rank']);
                return $item;
            })->values()->all();
        });

        return response()->json([
            'success' => true,
            'message' => 'Data lembur berhasil diambil.',
            'data' => $finalData,
        ]);
    }

    /**
     * Submit Pengajuan Lembur
     */
    public function storeLembur(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $request->validate([
            'nik' => 'required|string',
            'tanggal' => 'required|date',
            'jam_mulai' => 'required|string',
            'jam_selesai' => 'required|string',
            'kegiatan' => 'required|string',
        ]);

        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower($authUser->role ?? '');
        $isPrivileged = in_array($userLevel, ['1', '2', '7']) || in_array($dbRole, ['sdm', 'admin']);

        if (! $isPrivileged && (string) $request->nik !== (string) $authUser->nik) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang mengajukan lembur untuk pegawai lain.',
            ], 403);
        }

        $pegawai = ($isPrivileged && (string) $request->nik !== (string) $authUser->nik)
            ? DB::table('pegawai')->where('nik', $request->nik)->first()
            : $authUser;

        if (! $pegawai) {
            return response()->json(['success' => false, 'message' => 'Pegawai tidak ditemukan.'], 404);
        }

        $jamMulai = strtotime($request->jam_mulai);
        $jamSelesai = strtotime($request->jam_selesai);
        $hours = ($jamSelesai && $jamMulai && $jamSelesai > $jamMulai) ? round(($jamSelesai - $jamMulai) / 3600, 1) : 3;
        $uangLembur = (int) round($hours * \App\Http\Controllers\PrestasiController::RATE_LEMBUR_PER_JAM);

        $bulanNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $t = strtotime($request->tanggal);
        $m = (int) date('n', $t);
        $y = date('Y', $t);
        $periodeStr = ($bulanNames[$m] ?? date('F', $t)) . " $y";

        $id = DB::table('lembur')->insertGetId([
            'pegawai_id' => $pegawai->id,
            'bulan' => $periodeStr,
            'jam_lembur' => $hours,
            'uang_lembur' => $uangLembur,
            'created_at' => now(),
        ]);

        Cache::forget("api_lembur_{$pegawai->id}");

        AuditLogController::record(
            'CREATE',
            'Lembur (Mobile)',
            "Pegawai mengajukan lembur {$hours} jam pada periode {$periodeStr} melalui mobile",
            (string) $pegawai->nik,
            (string) ($pegawai->name ?? $pegawai->nama),
            $pegawai->role ?? 'Pegawai',
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan lembur berhasil dikirim.',
            'data' => ['id' => $id],
        ]);
    }

    /**
     * Data & Submit Pengaduan
     */
    /**
     * Format array/list PHP menjadi literal ARRAY PostgreSQL {"a","b"}
     */
    protected function toPgArray($items): ?string
    {
        return PgArrayHelper::encode($items);
    }

    /**
     * Validasi file dokumen: HANYA memperbolehkan format PDF, Word (.doc, .docx), Excel (.xls, .xlsx).
     * Format gambar dan lainnya diblokir.
     */
    protected function validateDokumenFiles($files): ?string
    {
        if (empty($files)) {
            return null;
        }
        $list = is_array($files) ? $files : (is_string($files) ? (json_decode($files, true) ?: [$files]) : []);
        $allowedExtensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
        $disallowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/svg+xml'];

        foreach ($list as $item) {
            if (!is_string($item)) continue;
            $lower = strtolower(trim($item));
            if (empty($lower)) continue;

            foreach ($disallowedMimes as $mime) {
                if (str_contains($lower, "data:$mime")) {
                    return 'Format gambar tidak diizinkan di bagian Dokumen. Hanya file PDF (.pdf), Word (.doc, .docx), atau Excel (.xls, .xlsx) yang diperbolehkan.';
                }
            }

            $ext = '';
            if (preg_match('/name=[^;]*\.([a-z0-9]+)/i', $lower, $m)) {
                $ext = strtolower($m[1]);
            } else {
                $clean = explode('?', $lower)[0];
                $parts = explode('.', $clean);
                if (count($parts) > 1) {
                    $ext = strtolower(end($parts));
                }
            }

            if (!empty($ext) && !in_array($ext, $allowedExtensions)) {
                return "File dengan ekstensi \".$ext\" tidak diizinkan di bagian Dokumen. Hanya file PDF (.pdf), Word (.doc, .docx), atau Excel (.xls, .xlsx) yang diperbolehkan.";
            }
        }
        return null;
    }

    /**
     * Menormalkan kolom ARRAY PostgreSQL menjadi array JSON PHP bersih
     * serta menyertakan riwayat status pengaduan secara utuh.
     */
    protected function normalizePengaduanRows($rows): array
    {
        $arrayFields = [
            'foto_bukti', 'dokumen_pendukung', 'video_bukti', 'voice_note',
            'investigasi_foto', 'investigasi_video', 'investigasi_voice', 'investigasi_dokumen',
            'hasil_foto', 'hasil_dokumen', 'hasil_voice', 'hasil_video'
        ];

        $ids = collect($rows)->pluck('id')->filter()->values()->all();
        $riwayatByPengaduan = [];
        if (! empty($ids)) {
            try {
                $riwayatRows = DB::table('riwayat_status_pengaduan')
                    ->whereIn('pengaduan_id', $ids)
                    ->orderBy('tanggal', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();
                foreach ($riwayatRows as $r) {
                    $riwayatByPengaduan[$r->pengaduan_id][] = (array) $r;
                }
            } catch (\Throwable $e) {
                $riwayatByPengaduan = [];
            }
        }

        $rowsArray = is_array($rows) ? $rows : $rows->all();
        $investigasiByPengaduan = \App\Support\PengaduanInvestigasiHelper::getHistoryMapForRows($rowsArray);

        return collect($rows)->map(function ($row) use ($arrayFields, $riwayatByPengaduan, $investigasiByPengaduan) {
            $arr = (array) $row;
            foreach ($arrayFields as $f) {
                $arr[$f] = PgArrayHelper::parse($arr[$f] ?? null);
            }
            $rowId = $arr['id'] ?? null;
            if ($rowId !== null && ! isset($arr['riwayat_status'])) {
                $arr['riwayat_status'] = $riwayatByPengaduan[$rowId] ?? [];
            }
            if ($rowId !== null && ! isset($arr['riwayat_investigasi'])) {
                $arr['riwayat_investigasi'] = $investigasiByPengaduan[$rowId] ?? [];
            }
            if (! empty($arr['anonim'])) {
                $arr['nama_pegawai'] = 'Anonim';
                $arr['nik'] = 'Anonim';
                $arr['pelapor_id'] = null;
            }
            return $arr;
        })->all();
    }

    public function pengaduan(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower($authUser->role ?? '');
        $divisiKadiv = $authUser->divisi_kadiv ?? null;
        $isManager = in_array($userLevel, ['1', '7']) || in_array($dbRole, ['sdm', 'admin', 'direktur', 'kspi', 'kadiv', 'kadivkategori', 'tpdpk']);

        $normalizePengaduanList = function ($rows) {
            return $this->normalizePengaduanRows($rows);
        };

        // Jika peran manajerial meminta kotak masuk kasus (scope=role atau tab=masuk)
        if ($isManager && ($request->query('scope') === 'role' || $request->query('tab') === 'masuk')) {
            $query = DB::table('pengaduan_pegawai')
                ->select(
                    'pengaduan_pegawai.*',
                    DB::raw("(SELECT keterangan FROM riwayat_status_pengaduan WHERE pengaduan_id = pengaduan_pegawai.id AND keterangan IS NOT NULL AND TRIM(keterangan) != '' ORDER BY id DESC LIMIT 1) as keterangan_terakhir")
                );

            if ($dbRole === 'kadiv' || $dbRole === 'kadivkategori') {
                $categories = ($divisiKadiv === 'teknik')
                    ? ['Pelanggaran Teknik']
                    : ['Pelanggaran Administrasi', 'Umum'];
                $userName = trim((string) ($authUser->name ?? $authUser->nama ?? ''));
                $userNik = trim((string) ($authUser->nik ?? ''));
                $query->where(function ($q) use ($categories, $divisiKadiv, $authUser, $userName, $userNik) {
                    $q->whereIn('kategori', $categories)
                        ->orWhere(function ($sub) use ($divisiKadiv) {
                            $sub->where('eksekutor', 'kadiv')
                                ->whereRaw('LOWER(COALESCE(eksekutor_divisi_kadiv, \'\')) = ?', [strtolower((string) $divisiKadiv)]);
                        })
                        ->orWhere(function ($sub) use ($divisiKadiv) {
                            $sub->where('eksekutor_tindak_lanjut', 'kadiv')
                                ->whereRaw('LOWER(COALESCE(eksekutor_tindak_lanjut_divisi_kadiv, \'\')) = ?', [strtolower((string) $divisiKadiv)]);
                        });
                    if (!empty($authUser->id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $authUser->id)) {
                        $q->orWhere('executor_id', (string) $authUser->id);
                    }
                    if ($userName !== '') {
                        $q->orWhereRaw("LOWER(COALESCE(petugas_investigasi, '')) LIKE ?", ['%' . strtolower($userName) . '%']);
                    }
                    if ($userNik !== '') {
                        $q->orWhereRaw("LOWER(COALESCE(petugas_investigasi, '')) LIKE ?", ['%' . strtolower($userNik) . '%']);
                    }
                });
            } elseif ($dbRole === 'kspi') {
                $query->whereIn('status', [
                    'reviewKspi', 'telaahAwalKspi', 'menungguReviewKspi', 'menungguPilihEksekutor',
                    'ditolakDirektur', 'peninjauanKembali', 'menungguInvestigasi', 'investigasiBerjalan',
                    'revisiInvestigasi', 'hasilInvestigasiMasuk', 'tindakLanjutBerjalan',
                    'menungguDirutTahap1', 'disposisiDirutTahap1',
                    'menungguDirutTahap2', 'menungguDirutTahap3', 'putusanDirutTahap2', 'menungguPilihEksekutorTindakLanjut',
                    'menungguSdm', 'sdmPemberianSanksi', 'tindakLanjutSdm',
                    'selesai', 'arsip',
                ]);
            } elseif ($dbRole === 'direktur') {
                $query->where(function ($q) {
                    $q->whereIn('status', [
                        'menungguDirutTahap1', 'disposisiDirutTahap1',
                        'menungguPilihEksekutor',
                        'menungguInvestigasi', 'investigasiBerjalan', 'revisiInvestigasi',
                        'menungguReviewKspi', 'hasilInvestigasiMasuk',
                        'menungguDirutTahap2', 'menungguDirutTahap3', 'putusanDirutTahap2', 'ditolakDirektur', 'peninjauanKembali',
                        'menungguPilihEksekutorTindakLanjut', 'tindakLanjutBerjalan',
                        'menungguSdm', 'sdmPemberianSanksi', 'tindakLanjutSdm',
                        'selesai', 'arsip',
                    ])
                        ->orWhereNotNull('keputusan_dirut_tahap1')
                        ->orWhereNotNull('keputusan_dirut_tahap2');
                });
            } elseif ($dbRole === 'tpdpk') {
                $userName = trim((string) ($authUser->name ?? $authUser->nama ?? ''));
                $userNik = trim((string) ($authUser->nik ?? ''));
                $query->where(function ($q) use ($authUser, $userName, $userNik) {
                    $q->where('eksekutor', 'tpdpk')
                        ->orWhere('eksekutor_tindak_lanjut', 'tpdpk')
                        ->orWhere('status', 'menungguInvestigasi');
                    if (!empty($authUser->id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $authUser->id)) {
                        $q->orWhere('executor_id', (string) $authUser->id);
                    }
                    if ($userName !== '') {
                        $q->orWhereRaw("LOWER(COALESCE(petugas_investigasi, '')) LIKE ?", ['%' . strtolower($userName) . '%']);
                    }
                    if ($userNik !== '') {
                        $q->orWhereRaw("LOWER(COALESCE(petugas_investigasi, '')) LIKE ?", ['%' . strtolower($userNik) . '%']);
                    }
                });
            } elseif ($dbRole === 'sdm' || $userLevel === '1') {
                $query->where(function ($q) {
                    $q->whereIn('status', ['menungguSdm', 'sdmPemberianSanksi', 'tindakLanjutSdm', 'selesai'])
                        ->orWhereNotNull('nomor_surat_putusan')
                        ->orWhereNotNull('file_surat_putusan');
                });
            }

            $raw = $query->orderByDesc('created_at')->get();
            $data = $normalizePengaduanList($raw);

            return response()->json([
                'success' => true,
                'message' => 'Kotak masuk pengaduan peran berhasil diambil',
                'data' => $data,
            ]);
        }

        $pegawai = $this->getPegawaiByRequest($request);
        if ($resp = $this->checkPegawaiAccess($pegawai)) {
            return $resp;
        }

        $raw = DB::table('pengaduan_pegawai')
            ->where('pelapor_id', $pegawai->id)
            ->orWhere('nik', $pegawai->nik)
            ->orderByDesc('created_at')
            ->get();
        $data = $normalizePengaduanList($raw);

        return response()->json([
            'success' => true,
            'message' => 'Data pengaduan berhasil diambil',
            'data' => $data,
        ]);
    }

    /**
     * Detail pengaduan tunggal beserta lampiran bersih dan riwayat status.
     */
    public function showPengaduan(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $row = DB::table('pengaduan_pegawai')
            ->select(
                'pengaduan_pegawai.*',
                DB::raw("(SELECT keterangan FROM riwayat_status_pengaduan WHERE pengaduan_id = pengaduan_pegawai.id AND keterangan IS NOT NULL AND TRIM(keterangan) != '' ORDER BY id DESC LIMIT 1) as keterangan_terakhir")
            )
            ->where('id', $id)
            ->first();

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Pengaduan tidak ditemukan.'], 404);
        }

        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower($authUser->role ?? '');
        $isManager = in_array($userLevel, ['1', '7']) ||
            in_array($dbRole, ['sdm', 'admin', 'direktur', 'kspi', 'kadiv', 'kadivkategori', 'tpdpk']);
        $isPelapor = ((string) ($row->pelapor_id ?? '') === (string) $authUser->id) ||
            ((string) ($row->nik ?? '') === (string) $authUser->nik);
        $isTerlapor = ! empty($row->nik_pelaku) && (string) $row->nik_pelaku === (string) $authUser->nik;
        $isExecutor = (! empty($row->executor_id) && (string) $row->executor_id === (string) $authUser->id) ||
            (! empty($row->petugas_investigasi) && ! empty($authUser->nik) && str_contains((string) $row->petugas_investigasi, (string) $authUser->nik));

        if (! $isManager && ! $isPelapor && ! $isTerlapor && ! $isExecutor) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang melihat pengaduan ini.',
            ], 403);
        }

        $normalized = $this->normalizePengaduanRows([$row]);

        return response()->json([
            'success' => true,
            'message' => 'Detail pengaduan berhasil diambil',
            'data' => $normalized[0] ?? (array) $row,
        ]);
    }

    public function storePengaduan(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $request->validate([
            'nik' => 'required|string',
            'subjek' => 'required|string',
            'pesan' => 'required|string',
        ]);

        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower($authUser->role ?? '');
        $isPrivileged = in_array($userLevel, ['1', '2', '7']) || in_array($dbRole, ['sdm', 'admin']);

        if (! $isPrivileged && (string) $request->nik !== (string) $authUser->nik) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang mengirim pengaduan atas nama pegawai lain.',
            ], 403);
        }

        $pegawai = ($isPrivileged && (string) $request->nik !== (string) $authUser->nik)
            ? DB::table('pegawai')->where('nik', $request->nik)->first()
            : $authUser;

        if (! $pegawai) {
            return response()->json(['success' => false, 'message' => 'Pegawai tidak ditemukan.'], 404);
        }

        $now = now();
        $nomorPengaduan = 'PGD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $kategori = $request->input('kategori') ?: 'Pelanggaran Administrasi';
        $status = 'menungguKadiv';
        $pihakTerlapor = trim((string) ($request->input('pihak_terlapor') ?? ''));
        $nikPelaku = trim((string) ($request->input('nik_pelaku') ?? ''));
        $jabatanPelaku = trim((string) ($request->input('jabatan_pelaku') ?? ''));
        $anonim = $request->boolean('anonim', false);

        $fotoBukti = $request->input('foto_bukti');
        $dokumenPendukung = $request->input('dokumen_pendukung');
        $videoBukti = $request->input('video_bukti');
        $voiceNote = $request->input('voice_note');

        if ($err = $this->validateDokumenFiles($dokumenPendukung)) {
            return response()->json([
                'success' => false,
                'message' => $err,
            ], 422);
        }

        $id = DB::transaction(function () use (
            $nomorPengaduan,
            $pegawai,
            $kategori,
            $request,
            $now,
            $pihakTerlapor,
            $nikPelaku,
            $jabatanPelaku,
            $anonim,
            $fotoBukti,
            $dokumenPendukung,
            $videoBukti,
            $voiceNote,
            $status
        ) {
            $newId = DB::table('pengaduan_pegawai')->insertGetId([
                'nomor_pengaduan' => $nomorPengaduan,
                'pelapor_id' => $pegawai->id,
                'kategori' => $kategori,
                'judul' => $request->subjek,
                'deskripsi' => $request->pesan,
                'tanggal_pengaduan' => $now,
                'nama_pegawai' => $pegawai->name,
                'nik' => $pegawai->nik,
                'cabang' => $pegawai->unit_kerja ?? 'Kantor Pusat',
                'golongan' => $pegawai->golongan ?? '',
                'pihak_terlapor' => !empty($pihakTerlapor) ? $pihakTerlapor : null,
                'nik_pelaku' => !empty($nikPelaku) ? $nikPelaku : null,
                'jabatan_pelaku' => !empty($jabatanPelaku) ? $jabatanPelaku : null,
                'anonim' => $anonim,
                'foto_bukti' => $this->toPgArray($fotoBukti),
                'dokumen_pendukung' => $this->toPgArray($dokumenPendukung),
                'video_bukti' => $this->toPgArray($videoBukti),
                'voice_note' => $this->toPgArray($voiceNote),
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Catat di Riwayat Status Pengaduan (Audit trail)
            DB::table('riwayat_status_pengaduan')->insert([
                'pengaduan_id' => $newId,
                'status' => $status,
                'status_lama' => null,
                'oleh' => $anonim ? 'Anonim' : ($pegawai->name ?? $pegawai->nama),
                'role' => 'pegawai',
                'aksi' => 'Pengaduan dibuat',
                'keterangan' => !empty($pihakTerlapor) ? ('Pelaku diadukan: ' . $pihakTerlapor . (!empty($nikPelaku) ? ' · NIK ' . $nikPelaku : '')) : 'Pengaduan berhasil diajukan oleh pelapor',
                'tanggal' => $now,
                'created_at' => $now,
            ]);

            return $newId;
        });

        AuditLogController::record(
            'CREATE',
            'Pengaduan (Mobile)',
            "Mengajukan pengaduan baru: \"{$request->subjek}\" (No: {$nomorPengaduan}) melalui mobile",
            (string) $pegawai->nik,
            (string) ($pegawai->name ?? $pegawai->nama),
            $pegawai->role ?? 'Pegawai',
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        $createdRow = DB::table('pengaduan_pegawai')->where('id', $id)->first();
        if ($createdRow) {
            $this->dispatchPengaduanNotification($createdRow, $status, 'Pengaduan dibuat');
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengaduan berhasil dikirim dan menunggu verifikasi Kadiv.',
            'data' => ['id' => $id, 'nomor_pengaduan' => $nomorPengaduan, 'status' => $status],
        ]);
    }

    /**
     * Otorisasi pembaruan status pengaduan berdasarkan role / penugasan eksekutor.
     */
    protected function authorizePengaduanStatusUpdate(object $authUser, object $pengaduan, Request $request)
    {
        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower((string) ($authUser->role ?? ''));
        $isManager = in_array($userLevel, ['1', '7'], true)
            || in_array($dbRole, ['sdm', 'admin', 'direktur', 'kspi', 'kadiv', 'kadivkategori', 'tpdpk'], true);

        if (! $isManager) {
            $isAssignedExecutor = ! empty($pengaduan->executor_id)
                && (string) $pengaduan->executor_id === (string) $authUser->id;
            $managerOnlyFields = [
                'keputusan_kadiv', 'keputusan_dirut_tahap1', 'keputusan_dirut_tahap2',
                'alasan_penolakan_direktur', 'eksekutor', 'eksekutor_divisi_kadiv',
                'eksekutor_tindak_lanjut', 'eksekutor_tindak_lanjut_divisi_kadiv',
                'nomor_surat_putusan', 'file_surat_putusan', 'jenis_sanksi',
                'catatan_sdm', 'arsip_pada_tahap', 'alasan_arsip',
            ];
            $touchesManagerField = false;
            foreach ($managerOnlyFields as $field) {
                if ($request->has($field)) {
                    $touchesManagerField = true;
                    break;
                }
            }

            if (! $isAssignedExecutor || $touchesManagerField) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: Anda tidak memiliki wewenang memperbarui status pengaduan.',
                ], 403);
            }
        }

        if (($request->has('keputusan_dirut_tahap1') || $request->has('keputusan_dirut_tahap2'))
            && ! in_array($dbRole, ['direktur', 'admin'], true) && $userLevel !== '7') {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Hanya Direktur yang berwenang mengambil keputusan tahap ini.',
            ], 403);
        }

        if (($request->has('nomor_surat_putusan') || $request->has('jenis_sanksi') || $request->has('file_surat_putusan'))
            && ! in_array($dbRole, ['sdm', 'admin', 'direktur'], true) && $userLevel !== '1') {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak: Hanya SDM atau pimpinan berwenang menerbitkan surat putusan sanksi.',
            ], 403);
        }

        return null;
    }

    /**
     * Update Status Pengaduan dari Mobile (Kadiv Aksi, Alihkan Kategori, dll)
     */
    public function updateStatusPengaduan(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        $pengaduan = DB::table('pengaduan_pegawai')->where('id', $id)->first();
        if (! $pengaduan) {
            return response()->json(['success' => false, 'message' => 'Pengaduan tidak ditemukan.'], 404);
        }

        $allowedExtra = [
            'executor_id', 'kategori_divisi',
            'keputusan_dirut_tahap1', 'catatan_dirut_tahap1',
            'keputusan_dirut_tahap2', 'catatan_dirut_tahap2',
            'alasan_penolakan_direktur', 'catatan_peninjauan_kembali', 'tindak_lanjut_diminta',
            'eksekutor', 'petugas_investigasi', 'hasil_investigasi',
            'kesimpulan_investigasi', 'catatan_review_kspi',
            'catatan_review_hasil_kspi', 'eksekutor_tindak_lanjut',
            'eksekutor_divisi_kadiv', 'eksekutor_tindak_lanjut_divisi_kadiv',
            'arsip_pada_tahap', 'alasan_arsip', 'catatan_tindak_lanjut_selesai',
            'catatan_sdm', 'nomor_surat_putusan', 'jenis_sanksi', 'file_surat_putusan',
            'tanggal_surat_putusan',
            'surat_rekomendasi', 'tanggal_hasil_investigasi',
            'foto_bukti', 'dokumen_pendukung', 'video_bukti', 'voice_note',
            'investigasi_foto', 'investigasi_video', 'investigasi_voice', 'investigasi_dokumen',
            'hasil_foto', 'hasil_dokumen', 'hasil_voice', 'hasil_video',
        ];

        $extraInput = $request->input('extra');
        if (is_array($extraInput)) {
            $filteredExtra = array_intersect_key($extraInput, array_flip(array_merge(
                $allowedExtra,
                ['keputusan_kadiv', 'catatan_kadiv', 'kategori']
            )));
            if (! empty($filteredExtra)) {
                $request->merge($filteredExtra);
            }
        }

        if ($authErr = $this->authorizePengaduanStatusUpdate($authUser, $pengaduan, $request)) {
            return $authErr;
        }

        $now = now();
        $statusBaru = $request->input('status');
        $statusLama = $pengaduan->status;
        $kategoriBaru = $request->input('kategori');
        $catatan = $request->input('catatan');
        $aksi = $request->input('aksi') ?: 'Pembaruan status pengaduan';
        $roleName = $authUser->role ?? 'pegawai';
        $oleh = $authUser->name ?? $authUser->nama ?? 'Sistem';

        $updateData = ['updated_at' => $now];
        if (!empty($statusBaru)) {
            $updateData['status'] = $statusBaru;
        }
        if (!empty($kategoriBaru)) {
            $updateData['kategori'] = $kategoriBaru;
        }
        if ($request->has('keputusan_kadiv')) {
            $updateData['keputusan_kadiv'] = $request->input('keputusan_kadiv');
        }
        if ($request->has('catatan_kadiv')) {
            $updateData['catatan_kadiv'] = $request->input('catatan_kadiv');
        }

        if ($request->has('dokumen_pendukung')) {
            if ($err = $this->validateDokumenFiles($request->input('dokumen_pendukung'))) {
                return response()->json(['success' => false, 'message' => $err], 422);
            }
        }
        if ($request->has('investigasi_dokumen')) {
            if ($err = $this->validateDokumenFiles($request->input('investigasi_dokumen'))) {
                return response()->json(['success' => false, 'message' => $err], 422);
            }
        }

        $arrayCols = [
            'foto_bukti', 'dokumen_pendukung', 'video_bukti', 'voice_note',
            'investigasi_foto', 'investigasi_video', 'investigasi_voice', 'investigasi_dokumen',
            'hasil_foto', 'hasil_dokumen', 'hasil_voice', 'hasil_video',
        ];
        foreach ($allowedExtra as $col) {
            if ($request->has($col)) {
                $val = $request->input($col);
                if (in_array($col, ['eksekutor', 'eksekutor_divisi_kadiv', 'eksekutor_tindak_lanjut', 'eksekutor_tindak_lanjut_divisi_kadiv']) && is_string($val)) {
                    $val = strtolower($val);
                }
                if ($col === 'executor_id') {
                    $valStr = trim((string) $val);
                    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $valStr)) {
                        $peg = DB::table('pegawai')->where('nik', $valStr)->orWhere('name', 'ilike', $valStr)->first(['id']);
                        $val = $peg ? $peg->id : null;
                    } else {
                        $val = $valStr;
                    }
                }
                if (in_array($col, $arrayCols)) {
                    $val = $this->toPgArray($val);
                }
                $updateData[$col] = $val;
            }
        }

        \App\Support\PengaduanInvestigasiHelper::ensureTable();

        if ($statusBaru === 'menungguDirutTahap2') {
            $hasPkHistory = false;
            try {
                $hasPkHistory = DB::table('riwayat_investigasi_pengaduan')
                    ->where('pengaduan_id', (int) $id)
                    ->where('jenis_tahap', 'peninjauan_kembali')
                    ->exists();
            } catch (\Throwable $e) {}

            $isPkCycle = $hasPkHistory
                || ! empty($pengaduan->catatan_peninjauan_kembali)
                || str_contains(strtolower((string) ($pengaduan->keputusan_dirut_tahap2 ?? '')), 'peninjauan')
                || str_contains(strtolower((string) ($pengaduan->keputusan_dirut_tahap2 ?? '')), 'tolak')
                || $statusLama === 'peninjauanKembali';
            if ($isPkCycle) {
                $statusBaru = 'menungguDirutTahap3';
                $updateData['status'] = 'menungguDirutTahap3';
            }
        }

        $isPeninjauanKembaliRequest = ($statusLama === 'menungguDirutTahap2' && in_array($statusBaru, ['menungguPilihEksekutor', 'peninjauanKembali'], true))
            || $request->filled('catatan_peninjauan_kembali');
        $isSubmitInvestigasi = $request->has('hasil_investigasi')
            || $request->has('kesimpulan_investigasi')
            || $request->has('surat_rekomendasi');

        DB::transaction(function () use (
            $id,
            $pengaduan,
            $request,
            $now,
            &$statusBaru,
            $statusLama,
            &$aksi,
            &$catatan,
            $roleName,
            $oleh,
            &$updateData,
            $isPeninjauanKembaliRequest,
            $isSubmitInvestigasi
        ) {
            if ($isPeninjauanKembaliRequest) {
                \App\Support\PengaduanInvestigasiHelper::snapshotExistingBeforeOverwrite($pengaduan);
            }

            if ($isSubmitInvestigasi) {
                $savedInv = \App\Support\PengaduanInvestigasiHelper::recordRound((int) $id, $pengaduan, [
                    'eksekutor' => $updateData['eksekutor'] ?? ($pengaduan->eksekutor ?? null),
                    'eksekutor_divisi_kadiv' => $updateData['eksekutor_divisi_kadiv'] ?? ($pengaduan->eksekutor_divisi_kadiv ?? null),
                    'petugas_investigasi' => $updateData['petugas_investigasi'] ?? ($pengaduan->petugas_investigasi ?? $oleh),
                    'oleh' => $oleh,
                    'role' => $roleName,
                    'kesimpulan_investigasi' => $updateData['kesimpulan_investigasi'] ?? ($request->input('kesimpulan_investigasi') ?: $pengaduan->kesimpulan_investigasi),
                    'hasil_investigasi' => $updateData['hasil_investigasi'] ?? $request->input('hasil_investigasi'),
                    'surat_rekomendasi' => $updateData['surat_rekomendasi'] ?? $request->input('surat_rekomendasi'),
                    'investigasi_foto' => $request->has('investigasi_foto') ? $request->input('investigasi_foto') : [],
                    'investigasi_dokumen' => $request->has('investigasi_dokumen') ? $request->input('investigasi_dokumen') : [],
                    'investigasi_video' => $request->has('investigasi_video') ? $request->input('investigasi_video') : [],
                    'investigasi_voice' => $request->has('investigasi_voice') ? $request->input('investigasi_voice') : [],
                    'tanggal' => $now,
                ]);

                if (empty(trim((string) $catatan))) {
                    $catatan = \App\Support\PengaduanInvestigasiHelper::buildTimelineSummary(
                        (int) ($savedInv['tahap_ke'] ?? 1),
                        (string) ($savedInv['jenis_tahap'] ?? 'investigasi_awal'),
                        $savedInv['kesimpulan_investigasi'] ?? null,
                        $savedInv['petugas_investigasi'] ?? $oleh,
                        $savedInv['hasil_investigasi'] ?? null,
                        $savedInv['surat_rekomendasi'] ?? null,
                        PgArrayHelper::parse($savedInv['investigasi_foto'] ?? null),
                        PgArrayHelper::parse($savedInv['investigasi_dokumen'] ?? null),
                        PgArrayHelper::parse($savedInv['investigasi_video'] ?? null),
                        PgArrayHelper::parse($savedInv['investigasi_voice'] ?? null)
                    );
                }
                if (($savedInv['jenis_tahap'] ?? '') === 'peninjauan_kembali' && ! str_contains(strtolower($aksi), 'peninjauan')) {
                    $kesLbl = strtolower((string) ($savedInv['kesimpulan_investigasi'] ?? '')) === 'terbukti' ? 'TERBUKTI' : 'TIDAK TERBUKTI';
                    $aksi = "Hasil investigasi Peninjauan Kembali Putaran #{$savedInv['tahap_ke']} dikirim ({$kesLbl})";
                }
            }

            if ($statusBaru === 'investigasiBerjalan') {
                try {
                    DB::table('tasks')
                        ->where('pengaduan_id', $id)
                        ->where('is_active', true)
                        ->where('status', 'Selesai')
                        ->update(['is_active' => false, 'updated_at' => $now]);
                } catch (\Throwable $e) {
                    // ignore if tasks table unavailable in minimal tests
                }
            }

            DB::table('pengaduan_pegawai')->where('id', $id)->update($updateData);

            DB::table('riwayat_status_pengaduan')->insert([
                'pengaduan_id' => $id,
                'status' => $statusBaru ?: $statusLama,
                'status_lama' => $statusLama,
                'oleh' => $oleh,
                'role' => $roleName,
                'aksi' => $aksi,
                'keterangan' => $catatan,
                'tanggal' => $now,
                'created_at' => $now,
            ]);
        });

        // Sinkronisasi sekunder ke `sk_sanksi` dijalankan DI LUAR transaksi utama agar constraint DB
        // tidak membatalkan (SQLSTATE 25P02) perubahan status pengaduan, sekaligus menjaga dokumen 4-slot utuh.
        if (! empty($updateData['nomor_surat_putusan'])) {
            try {
                $pRow = DB::table('pengaduan_pegawai')->where('id', $id)->first();
                $terlaporNik = $pRow->nik_pelaku ?? $pRow->nik;
                $terlaporNama = $pRow->pihak_terlapor ?? $pRow->nama_pegawai;
                $peg = null;
                if (! empty($terlaporNik)) {
                    $peg = DB::table('pegawai')->where('nik', $terlaporNik)->first();
                }
                if (! $peg && ! empty($terlaporNama)) {
                    $peg = DB::table('pegawai')->where('name', 'ilike', '%' . $terlaporNama . '%')->first();
                }

                $existingSk = DB::table('sk_sanksi')->where('pengaduan_id', $id)->first();
                $filePutusan = ! empty($updateData['file_surat_putusan']) ? (string) $updateData['file_surat_putusan'] : null;

                if ($existingSk) {
                    $existingDok = is_string($existingSk->dokumen)
                        ? (json_decode($existingSk->dokumen, true) ?: [])
                        : (is_array($existingSk->dokumen) ? $existingSk->dokumen : []);
                    if ($filePutusan !== null && empty($existingDok['sk'])) {
                        $existingDok['sk'] = [$filePutusan];
                    }

                    DB::table('sk_sanksi')->where('id', $existingSk->id)->update([
                        'nomor_sk' => $updateData['nomor_surat_putusan'],
                        'pegawai_id' => $existingSk->pegawai_id ?: ($peg->id ?? null),
                        'nik' => $peg->nik ?? $terlaporNik ?? $existingSk->nik ?? '-',
                        'nama_pegawai' => $peg->name ?? $terlaporNama ?? $existingSk->nama_pegawai ?? '-',
                        'jenis_sanksi' => $updateData['jenis_sanksi'] ?? $existingSk->jenis_sanksi ?? 'Sanksi Disiplin',
                        'jabatan_lama' => $existingSk->jabatan_lama ?: ($peg->jabatan ?? ($pRow->jabatan_pelaku ?: '-')),
                        'golongan_lama' => $existingSk->golongan_lama ?: ($peg->golongan ?? ($pRow->golongan ?: '-')),
                        'tanggal_berlaku' => $updateData['tanggal_surat_putusan'] ?? $existingSk->tanggal_berlaku ?? $now->toDateString(),
                        'ringkasan_pelanggaran' => $updateData['catatan_sdm'] ?? $existingSk->ringkasan_pelanggaran ?? "{$pRow->judul} ({$pRow->nomor_pengaduan})",
                        'dokumen' => json_encode($existingDok),
                        'diterbitkan_oleh' => $oleh,
                    ]);
                    $syncedSkId = (int) $existingSk->id;
                    $syncedTingkat = (string) ($existingSk->tingkat ?? 'Sedang');
                } else {
                    $buktiList = array_values(array_filter(array_merge(
                        PgArrayHelper::parse($pRow->foto_bukti ?? null),
                        PgArrayHelper::parse($pRow->dokumen_pendukung ?? null)
                    )));
                    $invList = array_values(array_filter(array_merge(
                        PgArrayHelper::parse($pRow->investigasi_foto ?? null),
                        PgArrayHelper::parse($pRow->investigasi_dokumen ?? null)
                    )));
                    $fallbackDoc = $filePutusan ?: 'Putusan-SDM';

                    $syncedSkId = (int) DB::table('sk_sanksi')->insertGetId([
                        'nomor_sk' => $updateData['nomor_surat_putusan'],
                        'pengaduan_id' => $id,
                        'pegawai_id' => $peg->id ?? null,
                        'nik' => $peg->nik ?? $terlaporNik ?? '-',
                        'nama_pegawai' => $peg->name ?? $terlaporNama ?? '-',
                        'jenis_sanksi' => $updateData['jenis_sanksi'] ?? 'Sanksi Disiplin',
                        'tingkat' => 'Sedang',
                        'jabatan_lama' => $peg->jabatan ?? ($pRow->jabatan_pelaku ?: '-'),
                        'golongan_lama' => $peg->golongan ?? ($pRow->golongan ?: '-'),
                        'nominal_penurunan_gaji' => 0,
                        'tanggal_berlaku' => $updateData['tanggal_surat_putusan'] ?? $now->toDateString(),
                        'ringkasan_pelanggaran' => $updateData['catatan_sdm'] ?? "{$pRow->judul} ({$pRow->nomor_pengaduan})",
                        'validasi_lisan_dirut' => true,
                        'disetujui_oleh' => 'Direktur Utama',
                        'dokumen' => json_encode([
                            'sk' => [$fallbackDoc],
                            'bukti_pelanggaran' => ! empty($buktiList) ? $buktiList : [$fallbackDoc],
                            'hasil_investigasi_spi' => ! empty($invList) ? $invList : [$fallbackDoc],
                            'keputusan_direksi' => [! empty($pRow->catatan_dirut_tahap2) ? $pRow->catatan_dirut_tahap2 : $fallbackDoc],
                        ]),
                        'diterbitkan_oleh' => $oleh,
                        'created_at' => $now,
                    ]);
                    $syncedTingkat = 'Sedang';
                }

                // Tembuskan juga ke tabel `sanksi` (SET Sanksi & Lap. Sanksi Pegawai Web)
                $this->syncSkSanksiToSanksiTable(
                    $syncedSkId,
                    $peg->id ?? ($existingSk->pegawai_id ?? null),
                    (string) $updateData['nomor_surat_putusan'],
                    (string) ($updateData['jenis_sanksi'] ?? ($existingSk->jenis_sanksi ?? 'Sanksi Disiplin')),
                    $syncedTingkat,
                    (string) ($updateData['tanggal_surat_putusan'] ?? ($existingSk->tanggal_berlaku ?? $now->toDateString())),
                    (string) ($updateData['catatan_sdm'] ?? "{$pRow->judul} ({$pRow->nomor_pengaduan})"),
                    $peg->jabatan ?? ($pRow->jabatan_pelaku ?: null),
                    (int) $id
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Sinkronisasi sk_sanksi api gagal: ' . $e->getMessage());
            }
        }

        AuditLogController::record(
            'UPDATE',
            'Pengaduan (Mobile)',
            "{$aksi} pada Pengaduan #{$pengaduan->nomor_pengaduan}: {$catatan}",
            (string) $authUser->nik,
            (string) $oleh,
            $roleName,
            $request->header('X-Device-Info') ?: ($request->header('User-Agent') ?: 'SIMPEG Mobile App')
        );

        $updatedRow = DB::table('pengaduan_pegawai')->where('id', $id)->first();
        $statusChanged = ! empty($statusBaru) && $statusBaru !== $statusLama;
        $kategoriChanged = ! empty($kategoriBaru) && $kategoriBaru !== ($pengaduan->kategori ?? null);
        if ($updatedRow && ($statusChanged || $kategoriChanged)) {
            $effectiveStatus = $statusBaru ?: $statusLama;
            $this->dispatchPengaduanNotification($updatedRow, (string) $effectiveStatus, $aksi, $catatan);
        }
        $normalizedData = $this->normalizePengaduanRows([$updatedRow]);

        return response()->json([
            'success' => true,
            'message' => 'Status pengaduan berhasil diperbarui.',
            'data' => $normalizedData[0] ?? (array) $updatedRow,
        ]);
    }

    /**
     * Dispatch OneSignal + DB `notifikasi` untuk setiap perpindahan status pengaduan dari mobile.
     */
    protected function dispatchPengaduanNotification(object $p, string $statusBaru, string $aksi, ?string $catatan = null): void
    {
        if (! class_exists(OneSignalService::class)) {
            return;
        }

        try {
            $id = (int) $p->id;
            $nomor = (string) ($p->nomor_pengaduan ?? "PGD-{$id}");
            $customData = [
                'type' => 'pengaduan',
                'id' => (string) $id,
                'pengaduan_id' => $id,
                'nomor' => $nomor,
            ];

            $kategoriLower = strtolower((string) ($p->kategori ?? ''));
            $divisiFromKategori = str_contains($kategoriLower, 'teknik') ? 'teknik' : 'administrasi';

            $statusLower = strtolower(trim($statusBaru));
            $judul = "Update Pengaduan {$nomor}";
            $pesan = "{$aksi} ({$nomor})." . (! empty($catatan) ? " Catatan: {$catatan}" : '');

            // Notifikasi ke pelapor (jika ada NIK)
            if (! empty($p->nik)) {
                OneSignalService::kirimNotifikasiPegawai(
                    (string) $p->nik,
                    $judul,
                    $pesan,
                    $customData
                );
            }

            // Notifikasi ke role/pihak tujuan tahapan berikutnya
            if ($statusLower === 'menunggukadiv' || $statusLower === 'menungguverifikasikadiv') {
                OneSignalService::kirimNotifikasiRole(
                    ['kadiv'],
                    "Pengaduan Baru {$nomor}",
                    "Pengaduan baru ({$p->judul}) masuk dan menunggu verifikasi Kadiv.",
                    $customData,
                    $divisiFromKategori
                );
            } elseif ($statusLower === 'reviewkspi' || $statusLower === 'menungguriviewkspi' || $statusLower === 'menunggureviewkspi' || $statusLower === 'menunggupiliheksekutor' || $statusLower === 'menunggupiliheksekutortindaklanjut') {
                OneSignalService::kirimNotifikasiRole(
                    ['kspi'],
                    "Pengaduan {$nomor} Perlu Tindakan KSPI",
                    "{$aksi} pada pengaduan {$nomor}.",
                    $customData
                );
            } elseif ($statusLower === 'menunggudiruttahap1' || $statusLower === 'menunggudiruttahap2' || $statusLower === 'menunggudiruttahap3') {
                OneSignalService::kirimNotifikasiRole(
                    ['direktur'],
                    "Pengaduan {$nomor} Menunggu Direktur",
                    "{$aksi} pada pengaduan {$nomor}.",
                    $customData
                );
            } elseif (in_array($statusLower, ['investigasiberjalan', 'tindaklanjutberjalan', 'tindaklanjut', 'revisiinvestigasi', 'menungguinvestigasi'], true)) {
                $executorNik = null;
                if (! empty($p->executor_id)) {
                    $executorNik = DB::table('pegawai')->where('id', $p->executor_id)->value('nik');
                }
                if (! empty($executorNik)) {
                    OneSignalService::kirimNotifikasiPegawai(
                        (string) $executorNik,
                        "Penugasan Pengaduan {$nomor}",
                        "Anda ditugaskan pada pengaduan {$nomor}: {$aksi}.",
                        ['type' => 'pengaduan', 'id' => (string) $id, 'pengaduan_id' => $id, 'nomor' => $nomor]
                    );
                } else {
                    $ekRole = strtolower((string) ($p->eksekutor ?: 'tpdpk'));
                    $ekDivisi = $ekRole === 'kadiv' ? ($p->eksekutor_divisi_kadiv ?? $divisiFromKategori) : null;
                    OneSignalService::kirimNotifikasiRole(
                        [$ekRole],
                        "Tugas Pengaduan {$nomor}",
                        "{$aksi} pada pengaduan {$nomor}.",
                        $customData,
                        $ekDivisi
                    );
                }
            } elseif ($statusLower === 'menunggusdm') {
                OneSignalService::kirimNotifikasiRole(
                    ['sdm'],
                    "Pengaduan {$nomor} Diteruskan ke SDM",
                    "Pengaduan {$nomor} menunggu tindak lanjut / Surat Putusan Sanksi dari SDM.",
                    $customData
                );
            } elseif ($statusLower === 'selesai' || $statusLower === 'arsip') {
                try {
                    DB::table('notifikasi')
                        ->where('pengaduan_id', $id)
                        ->where('dibaca', false)
                        ->update(['dibaca' => true]);
                } catch (\Throwable $e) {}

                $judulSelesai = $statusLower === 'arsip'
                    ? "Pengaduan {$nomor} Diarsipkan"
                    : "Pengaduan {$nomor} Selesai";
                $noSk = ! empty($p->nomor_surat_putusan) ? " ({$p->nomor_surat_putusan})" : '';
                $pesanSelesai = $statusLower === 'arsip'
                    ? "Pengaduan {$nomor} telah diarsipkan: {$aksi}."
                    : "Pengaduan {$nomor} telah selesai ditindaklanjuti{$noSk}: {$aksi}.";

                OneSignalService::kirimNotifikasiRole(
                    ['sdm', 'direktur', 'kspi'],
                    $judulSelesai,
                    $pesanSelesai,
                    $customData
                );

                if (! empty($p->nik_pelaku) && (string) $p->nik_pelaku !== (string) ($p->nik ?? '')) {
                    OneSignalService::kirimNotifikasiPegawai(
                        (string) $p->nik_pelaku,
                        $judulSelesai,
                        $pesanSelesai,
                        $customData
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController dispatchPengaduanNotification failed: ' . $e->getMessage());
        }
    }

    protected function isSdmOrAdmin($user): bool
    {
        if (! $user) {
            return false;
        }

        $userLevel = (string) ($user->userlevel ?? $user->role ?? '5');
        $dbRole = strtolower(trim((string) ($user->role ?? '')));
        $jabatan = strtolower(trim((string) ($user->jabatan ?? '')));

        return $userLevel === '1'
            || in_array($dbRole, ['sdm', 'admin'], true)
            || str_contains($jabatan, 'sdm');
    }

    protected function canManageAgenda($user): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->isSdmOrAdmin($user) || $this->isCutiApprover($user)) {
            return true;
        }

        $dbRole = strtolower(trim((string) ($user->role ?? '')));
        $jabatan = strtolower(trim((string) ($user->jabatan ?? '')));

        return in_array($dbRole, ['kadiv', 'kadivkategori', 'kspi', 'tpdpk', 'direktur', 'dirut'], true)
            || str_contains($jabatan, 'kadiv')
            || str_contains($jabatan, 'kepala divisi')
            || str_contains($jabatan, 'spi')
            || str_contains($jabatan, 'tpdpk')
            || str_contains($jabatan, 'direktur');
    }

    /**
     * API Dokumen Resmi Pegawai (SK & Diklat) yang diterbitkan oleh SDM
     */
    public function dokumenResmi(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        $scopeAll = $request->query('scope') === 'all' && $authUser && $this->isSdmOrAdmin($authUser);

        $pegawai = $scopeAll ? $authUser : $this->getPegawaiByRequest($request);
        if (! $scopeAll) {
            if ($resp = $this->checkPegawaiAccess($pegawai)) {
                return $resp;
            }
        }

        try {
            $pegawaiUuid = ($pegawai && ! empty($pegawai->id) && \Illuminate\Support\Str::isUuid((string) $pegawai->id))
                ? (string) $pegawai->id
                : null;
            $nik = (string) ($pegawai->nik ?? '');

            $query = DB::table('dokumen_pegawai');
            if (! $scopeAll) {
                $query->where(function ($q) use ($pegawaiUuid, $nik) {
                    if ($pegawaiUuid && \Illuminate\Support\Str::isUuid((string) $pegawaiUuid)) {
                        $q->where('pegawai_id', $pegawaiUuid);
                    }
                    if (! empty($nik)) {
                        $q->orWhereRaw('pegawai_id::text = ?', [(string) $nik]);
                    }
                    $q->orWhereNull('pegawai_id');
                });
            }

            $dokumenList = $query
                ->orderByDesc('created_at')
                ->get()
                ->map(function ($d) use ($request) {
                    $fileUrl = $d->file_url ?? '';
                    if (! empty($fileUrl) && $fileUrl !== '#' && ! str_starts_with($fileUrl, 'data:')) {
                        $parsed = parse_url($fileUrl);
                        $path = $parsed['path'] ?? '';
                        if (! empty($path) && str_starts_with($path, '/uploads/')) {
                            $fullPath = public_path(ltrim($path, '/'));
                            if (! File::exists($fullPath)) {
                                $cleanName = preg_replace('/^\d+_/', '', basename($path));
                                $matches = glob(public_path('uploads/dokumen/*') . $cleanName);
                                if (! empty($matches) && File::exists($matches[0])) {
                                    $path = '/uploads/dokumen/' . basename($matches[0]);
                                }
                            }
                            $fileUrl = $request->getSchemeAndHttpHost() . $path;
                        }
                    }

                    // Normalisasi kategori agar terbaca 'SK' atau 'Diklat' di Mobile
                    $rawKategori = strtolower(trim($d->kategori ?? ''));
                    $cleanKategori = 'Umum';
                    if (in_array($rawKategori, ['sk', 'surat_kerja'], true)) {
                        $cleanKategori = 'SK';
                    } elseif (in_array($rawKategori, ['diklat', 'surat_diklat'], true)) {
                        $cleanKategori = 'Diklat';
                    } elseif (! empty($d->kategori)) {
                        $cleanKategori = $d->kategori;
                    }

                    return [
                        'id' => $d->id,
                        'pegawai_id' => $d->pegawai_id,
                        'judul' => $d->judul ?? 'Dokumen Resmi Kepegawaian',
                        'kategori' => $cleanKategori,
                        'nomor' => $d->nomor ?? '-',
                        'file_url' => $fileUrl,
                        'file_nama' => $d->file_nama ?? 'dokumen.pdf',
                        'diunggah_oleh' => $d->diunggah_oleh ?? 'Admin SDM',
                        'created_at' => $d->created_at,
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $dokumenList,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil dokumen: ' . $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    /**
     * Download berkas dokumen resmi fisik langsung via API
     */
    public function downloadDokumen(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $doc = DB::table('dokumen_pegawai')->where('id', $id)->first();
        if (! $doc) {
            return response()->json(['success' => false, 'message' => 'Dokumen tidak ditemukan.'], 404);
        }

        // Verifikasi kepemilikan dokumen (IDOR prevention)
        if (! empty($doc->pegawai_id)) {
            $isOwner = ((string) $doc->pegawai_id === (string) $authUser->id) || ((string) $doc->pegawai_id === (string) $authUser->nik);
            $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
            $dbRole = strtolower($authUser->role ?? '');
            $isPrivileged = in_array($userLevel, ['1', '2', '7']) || in_array($dbRole, ['sdm', 'admin', 'direktur', 'kspi', 'kadiv']);

            if (! $isOwner && ! $isPrivileged) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: Anda tidak memiliki wewenang mengunduh dokumen pegawai lain.',
                ], 403);
            }
        }

        if (empty($doc->file_url) || $doc->file_url === '#') {
            return response()->json(['success' => false, 'message' => 'Berkas fisik dokumen belum diunggah oleh SDM.'], 404);
        }

        if (str_starts_with(strtolower((string) $doc->file_url), 'data:')) {
            $commaIdx = strpos((string) $doc->file_url, ',');
            if ($commaIdx !== false) {
                $header = substr((string) $doc->file_url, 5, $commaIdx - 5);
                $mime = explode(';', $header)[0] ?: 'application/octet-stream';
                $rawB64 = substr((string) $doc->file_url, $commaIdx + 1);
                $bytes = base64_decode(preg_replace('/\s+/', '', $rawB64), true);
                if ($bytes !== false) {
                    $fileName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($doc->file_nama ?? 'Dokumen.pdf'));
                    return response($bytes, 200, [
                        'Content-Type' => $mime,
                        'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
                    ]);
                }
            }
        }

        $parsedPath = parse_url($doc->file_url, PHP_URL_PATH);
        $relativePath = ltrim(str_replace(['../', '..\\', "\0"], '', $parsedPath ?? ''), '/\\');
        $publicRoot = realpath(public_path());
        $fullPath = public_path($relativePath);

        if (! File::exists($fullPath)) {
            $baseName = basename($relativePath);
            $fullPath = public_path('uploads/dokumen/' . $baseName);
        }

        if (! File::exists($fullPath) && ! empty($relativePath)) {
            $cleanName = basename(preg_replace('/^\d+_/', '', basename($relativePath)));
            $uploadDir = public_path('uploads/dokumen');
            if ($cleanName !== '' && File::isDirectory($uploadDir)) {
                foreach (File::files($uploadDir) as $fileInfo) {
                    if (str_ends_with($fileInfo->getFilename(), $cleanName)) {
                        $fullPath = $fileInfo->getPathname();
                        break;
                    }
                }
            }
        }

        $realFile = realpath($fullPath);
        if ($realFile && $publicRoot && str_starts_with($realFile, $publicRoot . DIRECTORY_SEPARATOR) && File::exists($realFile)) {
            return response()->download($realFile, $doc->file_nama ?? 'Dokumen.pdf');
        }

        return response()->json(['success' => false, 'message' => 'Berkas fisik tidak ditemukan di server.'], 404);
    }

    /**
     * API Pengumuman Perusahaan
     */
    public function pengumuman(Request $request)
    {
        $pegawai = $request->attributes->get('auth_user');
        $scopeAll = $request->query('scope') === 'all' && $pegawai && $this->isSdmOrAdmin($pegawai);

        try {
            $query = DB::table('pengumuman');
            if (! $scopeAll) {
                $query->where('aktif', true)
                    ->where(function ($q) {
                        $q->whereNull('kedaluwarsa_pada')
                          ->orWhere('kedaluwarsa_pada', '>=', now());
                    })
                    ->where(function ($q) {
                        $q->whereNull('terbit_pada')
                          ->orWhere('terbit_pada', '<=', now());
                    });
            }

            $rows = $query
                ->orderByDesc('disematkan')
                ->orderByDesc('terbit_pada')
                ->orderByDesc('created_at')
                ->get();

            $readMap = [];
            if ($pegawai && $rows->isNotEmpty()) {
                $readMap = DB::table('pengumuman_dibaca')
                    ->where('pegawai_id', $pegawai->id)
                    ->whereIn('pengumuman_id', $rows->pluck('id')->all())
                    ->pluck('pengumuman_id')
                    ->flip()
                    ->all();
            }

            $list = $rows->map(function ($p) use ($readMap) {
                    $isRead = isset($readMap[$p->id]);

                    $lampiranUrl = null;
                    if (! empty($p->lampiran_url)) {
                        $rawPath = (string) $p->lampiran_url;
                        if (str_contains($rawPath, '/storage/')) {
                            $subPath = ltrim(substr($rawPath, strpos($rawPath, '/storage/') + strlen('/storage/')), '/');
                            $lampiranUrl = url('/api/v1/storage/' . $subPath);
                        } elseif (str_starts_with($rawPath, 'http://') || str_starts_with($rawPath, 'https://')) {
                            $lampiranUrl = $rawPath;
                        } else {
                            $lampiranUrl = url('/api/v1/storage/' . ltrim($rawPath, '/'));
                        }
                    }

                    // Parse target_roles (bisa berupa format array PostgreSQL {a,b,c} atau JSON)
                    $targetRoles = PgArrayHelper::parse($p->target_roles ?? null);

                    return [
                        'id' => $p->id,
                        'judul' => $p->judul,
                        'isi' => $p->isi,
                        'prioritas' => ($p->prioritas === true || $p->prioritas === 1 || $p->prioritas === 'penting' || $p->prioritas === '1') ? 'penting' : 'umum',
                        'is_pinned' => (bool) ($p->disematkan ?? false),
                        'disematkan' => (bool) ($p->disematkan ?? false),
                        'aktif' => (bool) ($p->aktif ?? true),
                        'tgl_publikasi' => ! empty($p->terbit_pada) ? substr((string) $p->terbit_pada, 0, 10) : substr((string) $p->created_at, 0, 10),
                        'terbit_pada' => $p->terbit_pada,
                        'kedaluwarsa_pada' => $p->kedaluwarsa_pada,
                        'target_roles' => $targetRoles,
                        'penulis' => $p->pembuat ?? 'Admin SDM',
                        'pembuat' => $p->pembuat ?? 'Admin SDM',
                        'pembuat_id' => $p->pembuat_id ?? null,
                        'lampiran_url' => $lampiranUrl,
                        'lampiran_nama' => $p->lampiran_nama ?? null,
                        'is_read' => $isRead,
                        'created_at' => $p->created_at,
                        'updated_at' => $p->updated_at ?? null,
                    ];
                });

            return response()->json([
                'success' => true,
                'data' => $list,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController pengumuman error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data pengumuman.',
                'data' => [],
            ], 500);
        }
    }

    /**
     * API Tandai Pengumuman Telah Dibaca
     */
    public function markPengumumanRead(Request $request, $id)
    {
        $pegawai = $request->attributes->get('auth_user');
        if (! $pegawai) {
            return response()->json([
                'success' => false,
                'message' => 'Identitas pegawai tidak ditemukan.',
            ], 401);
        }

        try {
            DB::table('pengumuman_dibaca')->updateOrInsert(
                [
                    'pengumuman_id' => $id,
                    'pegawai_id' => $pegawai->id,
                ],
                [
                    'dibaca_pada' => now(),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Pengumuman ditandai sebagai telah dibaca.',
            ]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController markPengumumanRead error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Gagal menandai pengumuman sebagai terbaca.'], 500);
        }
    }

    /**
     * Daftar Notifikasi In-App Pegawai dari PostgreSQL `notifikasi`.
     */
    public function getNotifikasi(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal: Sesi tidak valid.'], 401);
        }

        $limit = min(max((int) $request->query('limit', 50), 1), 100);

        try {
            $unreadCount = DB::table('notifikasi')
                ->where('untuk_pegawai_id', $authUser->id)
                ->where('dibaca', false)
                ->count();

            $rawRows = DB::table('notifikasi')
                ->where('untuk_pegawai_id', $authUser->id)
                ->orderByDesc('waktu')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            $pengaduanIds = $rawRows->pluck('pengaduan_id')->filter()->unique()->values()->all();
            $pengaduanMeta = [];
            if (! empty($pengaduanIds)) {
                try {
                    $pengaduanRows = DB::table('pengaduan_pegawai')
                        ->whereIn('id', $pengaduanIds)
                        ->get(['id', 'status', 'nomor_surat_putusan']);
                    foreach ($pengaduanRows as $pgRow) {
                        $pengaduanMeta[(int) $pgRow->id] = $pgRow;
                    }
                } catch (\Throwable $e) {
                    $pengaduanMeta = [];
                }
            }

            $rows = $rawRows->map(function ($n) use ($pengaduanMeta) {
                    $meta = \App\Http\Controllers\NotifikasiController::resolveMeta($n);
                    $pgId = isset($n->pengaduan_id) ? (int) $n->pengaduan_id : null;
                    $pgInfo = ($pgId !== null && isset($pengaduanMeta[$pgId])) ? $pengaduanMeta[$pgId] : null;
                    $pgStatus = $pgInfo->status ?? null;
                    $pgStatusLabel = match (strtolower((string) $pgStatus)) {
                        'selesai' => 'Selesai (SK Terbit)',
                        'arsip' => 'Diarsipkan',
                        'menunggusdm', 'sdmpemberiansanksi', 'tindaklanjutsdm' => 'Menunggu SDM',
                        'menunggudiruttahap1' => 'Menunggu Dirut Tahap 1',
                        'menunggudiruttahap2' => 'Menunggu Dirut Tahap 2',
                        'menunggudiruttahap3' => 'Menunggu Dirut Tahap 3',
                        'investigasiberjalan', 'menungguinvestigasi' => 'Investigasi Berjalan',
                        'reviewkspi', 'menungguriviewkspi', 'menunggureviewkspi' => 'Review KSPI',
                        'menunggupiliheksekutor' => 'Pilih Eksekutor',
                        'menunggukadiv' => 'Menunggu Kadiv',
                        default => $pgStatus ? (string) $pgStatus : null,
                    };

                    return [
                        'id' => (int) $n->id,
                        'untuk_pegawai_id' => (string) $n->untuk_pegawai_id,
                        'judul' => (string) ($n->judul ?? ''),
                        'pesan' => (string) ($n->pesan ?? ''),
                        'dibaca' => (bool) ($n->dibaca ?? false),
                        'waktu' => (string) ($n->waktu ?? $n->created_at ?? now()->toIso8601String()),
                        'pengumuman_id' => isset($n->pengumuman_id) ? (int) $n->pengumuman_id : null,
                        'pengaduan_id' => $pgId,
                        'pengaduan_status' => $pgStatus,
                        'pengaduan_status_label' => $pgStatusLabel,
                        'nomor_surat_putusan' => $pgInfo->nomor_surat_putusan ?? null,
                        'task_id' => isset($n->task_id) ? (int) $n->task_id : null,
                        'type' => $meta['type'] ?? 'general',
                    ];
                })
                ->values();

            return response()->json([
                'success' => true,
                'unread_count' => $unreadCount,
                'data' => $rows,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController getNotifikasi error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil notifikasi.',
                'unread_count' => 0,
                'data' => [],
            ], 500);
        }
    }

    /**
     * Tandai satu notifikasi milik user terautentikasi sebagai dibaca.
     */
    public function markNotifikasiRead(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        try {
            $updated = DB::table('notifikasi')
                ->where('id', (int) $id)
                ->where('untuk_pegawai_id', $authUser->id)
                ->update(['dibaca' => true]);

            return response()->json([
                'success' => true,
                'updated' => $updated > 0,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController markNotifikasiRead error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Gagal memperbarui status notifikasi.'], 500);
        }
    }

    /**
     * Tandai semua notifikasi milik user terautentikasi sebagai dibaca.
     */
    public function markAllNotifikasiRead(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        try {
            $updated = DB::table('notifikasi')
                ->where('untuk_pegawai_id', $authUser->id)
                ->where('dibaca', false)
                ->update(['dibaca' => true]);

            return response()->json([
                'success' => true,
                'updated_count' => $updated,
            ]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController markAllNotifikasiRead error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Gagal menandai seluruh notifikasi sebagai dibaca.'], 500);
        }
    }

    /**
     * Layanan penyajian berkas penyimpanan publik dengan header CORS lengkap
     * untuk mencegah kendala blokir cross-origin pada Flutter Web & Mobile.
     */
    public function serveStorageFile(Request $request, string $path)
    {
        if ($request->isMethod('OPTIONS')) {
            return response('', 204, [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
                'Access-Control-Allow-Headers' => '*',
            ]);
        }

        if (str_contains($path, "\0") || str_contains($path, '..')) {
            return response()->json(['message' => 'Akses berkas ditolak.'], 403);
        }

        $safePath = ltrim(str_replace(['../', '..\\'], '', $path), '/\\');
        $safePath = preg_replace('#^(api/v1/|storage/)+#i', '', $safePath);
        foreach (explode('/', str_replace('\\', '/', $safePath)) as $seg) {
            if ($seg !== '' && str_starts_with($seg, '.')) {
                return response()->json(['message' => 'Akses berkas sensitif ditolak.'], 403);
            }
        }

        $allowedCandidates = [
            [storage_path('app/public'), storage_path('app/public/' . $safePath)],
            [public_path('storage'), public_path('storage/' . $safePath)],
            [public_path('uploads'), public_path($safePath)],
        ];

        $filePath = null;
        foreach ($allowedCandidates as [$rootDir, $candidate]) {
            $realRoot = realpath($rootDir);
            $realCandidate = realpath($candidate);
            if ($realRoot && $realCandidate && str_starts_with($realCandidate, $realRoot . DIRECTORY_SEPARATOR) && is_file($realCandidate)) {
                $filePath = $realCandidate;
                break;
            }
        }

        if (! $filePath) {
            return response()->json(['message' => 'Berkas tidak ditemukan.'], 404);
        }

        $mimeType = mime_content_type($filePath) ?: 'application/octet-stream';

        return response()->file($filePath, [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
            'Access-Control-Allow-Headers' => '*',
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * Helper format 1 baris pengumuman untuk API Mobile.
     */
    protected function formatPengumumanRow(object $p, bool $isRead = false): array
    {
        $lampiranUrl = null;
        if (! empty($p->lampiran_url)) {
            $rawPath = (string) $p->lampiran_url;
            if (str_contains($rawPath, '/storage/')) {
                $subPath = ltrim(substr($rawPath, strpos($rawPath, '/storage/') + strlen('/storage/')), '/');
                $lampiranUrl = url('/api/v1/storage/' . $subPath);
            } elseif (str_starts_with(strtolower($rawPath), 'data:') || str_starts_with($rawPath, 'http://') || str_starts_with($rawPath, 'https://')) {
                $lampiranUrl = $rawPath;
            } else {
                $lampiranUrl = url('/api/v1/storage/' . ltrim($rawPath, '/'));
            }
        }

        return [
            'id' => (int) $p->id,
            'judul' => $p->judul,
            'isi' => $p->isi,
            'prioritas' => ($p->prioritas === true || $p->prioritas === 1 || $p->prioritas === 'penting' || $p->prioritas === '1') ? 'penting' : 'umum',
            'is_pinned' => (bool) ($p->disematkan ?? false),
            'disematkan' => (bool) ($p->disematkan ?? false),
            'aktif' => (bool) ($p->aktif ?? true),
            'tgl_publikasi' => ! empty($p->terbit_pada) ? substr((string) $p->terbit_pada, 0, 10) : substr((string) $p->created_at, 0, 10),
            'terbit_pada' => $p->terbit_pada,
            'kedaluwarsa_pada' => $p->kedaluwarsa_pada,
            'target_roles' => PgArrayHelper::parse($p->target_roles ?? null),
            'penulis' => $p->pembuat ?? 'Admin SDM',
            'pembuat' => $p->pembuat ?? 'Admin SDM',
            'pembuat_id' => $p->pembuat_id ?? null,
            'lampiran_url' => $lampiranUrl,
            'lampiran_nama' => $p->lampiran_nama ?? null,
            'is_read' => $isRead,
            'created_at' => $p->created_at,
            'updated_at' => $p->updated_at ?? null,
        ];
    }

    public function storePengumuman(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->isSdmOrAdmin($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Hanya SDM/Admin yang dapat membuat pengumuman.'], 403);
        }

        $request->validate([
            'judul' => 'required|string|max:255',
            'isi' => 'required|string',
            'prioritas' => 'nullable',
            'disematkan' => 'nullable|boolean',
            'aktif' => 'nullable|boolean',
            'target_roles' => 'nullable|array',
            'terbit_pada' => 'nullable|date',
            'kedaluwarsa_pada' => 'nullable|date',
            'lampiran_url' => 'nullable|string',
            'lampiran_nama' => 'nullable|string|max:255',
        ]);

        $now = now();
        $prioritasRaw = $request->input('prioritas');
        $isPenting = $prioritasRaw === true || $prioritasRaw === 1 || $prioritasRaw === '1' || strtolower((string) $prioritasRaw) === 'penting';
        $targetRoles = $request->input('target_roles', ['pegawai', 'kadivKategori', 'kspi', 'tpdpk', 'direktur', 'sdm', 'keuangan']);
        $aktif = $request->has('aktif') ? $request->boolean('aktif') : true;

        $pembuatId = (! empty($authUser->id) && \Illuminate\Support\Str::isUuid((string) $authUser->id)) ? (string) $authUser->id : null;

        $id = DB::table('pengumuman')->insertGetId([
            'judul' => trim((string) $request->input('judul')),
            'isi' => trim((string) $request->input('isi')),
            'prioritas' => $isPenting,
            'disematkan' => $request->boolean('disematkan', false),
            'aktif' => $aktif,
            'target_roles' => $this->toPgArray(is_array($targetRoles) ? $targetRoles : []),
            'pembuat' => $authUser->name ?? 'Admin SDM',
            'pembuat_id' => $pembuatId,
            'terbit_pada' => $request->input('terbit_pada'),
            'kedaluwarsa_pada' => $request->input('kedaluwarsa_pada'),
            'lampiran_url' => $request->input('lampiran_url'),
            'lampiran_nama' => $request->input('lampiran_nama'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = DB::table('pengumuman')->where('id', $id)->first();
        if ($row && $aktif && (empty($row->terbit_pada) || Carbon::parse($row->terbit_pada)->lte($now)) && class_exists(OneSignalService::class)) {
            try {
                OneSignalService::kirimPengumuman(
                    (string) $row->judul,
                    (string) $row->isi,
                    is_array($targetRoles) ? $targetRoles : [],
                    ['type' => 'pengumuman', 'pengumuman_id' => (int) $id]
                );
            } catch (\Throwable $e) {
                Log::warning('storePengumuman OneSignal failed: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengumuman berhasil disimpan.',
            'data' => $row ? $this->formatPengumumanRow($row, false) : ['id' => $id],
        ]);
    }

    public function updatePengumuman(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->isSdmOrAdmin($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Hanya SDM/Admin yang dapat mengubah pengumuman.'], 403);
        }

        $existing = DB::table('pengumuman')->where('id', (int) $id)->first();
        if (! $existing) {
            return response()->json(['success' => false, 'message' => 'Pengumuman tidak ditemukan.'], 404);
        }

        $updateData = ['updated_at' => now()];
        if ($request->filled('judul')) {
            $updateData['judul'] = trim((string) $request->input('judul'));
        }
        if ($request->filled('isi')) {
            $updateData['isi'] = trim((string) $request->input('isi'));
        }
        if ($request->has('prioritas')) {
            $pRaw = $request->input('prioritas');
            $updateData['prioritas'] = ($pRaw === true || $pRaw === 1 || $pRaw === '1' || strtolower((string) $pRaw) === 'penting');
        }
        if ($request->has('disematkan')) {
            $updateData['disematkan'] = $request->boolean('disematkan');
        }
        if ($request->has('aktif')) {
            $updateData['aktif'] = $request->boolean('aktif');
        }
        if ($request->has('target_roles')) {
            $tr = $request->input('target_roles');
            $updateData['target_roles'] = $this->toPgArray(is_array($tr) ? $tr : []);
        }
        if ($request->has('terbit_pada')) {
            $updateData['terbit_pada'] = $request->input('terbit_pada');
        }
        if ($request->has('kedaluwarsa_pada')) {
            $updateData['kedaluwarsa_pada'] = $request->input('kedaluwarsa_pada');
        }
        if ($request->has('lampiran_url')) {
            $updateData['lampiran_url'] = $request->input('lampiran_url');
        }
        if ($request->has('lampiran_nama')) {
            $updateData['lampiran_nama'] = $request->input('lampiran_nama');
        }

        DB::table('pengumuman')->where('id', (int) $id)->update($updateData);
        $updated = DB::table('pengumuman')->where('id', (int) $id)->first();

        return response()->json([
            'success' => true,
            'message' => 'Pengumuman berhasil diperbarui.',
            'data' => $updated ? $this->formatPengumumanRow($updated, false) : null,
        ]);
    }

    public function togglePengumumanStatus(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->isSdmOrAdmin($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Hanya SDM/Admin yang dapat mengubah status pengumuman.'], 403);
        }

        $existing = DB::table('pengumuman')->where('id', (int) $id)->first();
        if (! $existing) {
            return response()->json(['success' => false, 'message' => 'Pengumuman tidak ditemukan.'], 404);
        }

        $aktif = $request->has('aktif') ? $request->boolean('aktif') : ! ((bool) $existing->aktif);
        DB::table('pengumuman')->where('id', (int) $id)->update([
            'aktif' => $aktif,
            'updated_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => $aktif ? 'Pengumuman diaktifkan.' : 'Pengumuman dinonaktifkan.',
            'data' => ['id' => (int) $id, 'aktif' => $aktif],
        ]);
    }

    public function deletePengumuman(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->isSdmOrAdmin($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Hanya SDM/Admin yang dapat menghapus pengumuman.'], 403);
        }

        $deleted = DB::table('pengumuman')->where('id', (int) $id)->delete();
        if (! $deleted) {
            return response()->json(['success' => false, 'message' => 'Pengumuman tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Pengumuman berhasil dihapus.']);
    }

    public function getAgenda(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        try {
            $query = DB::table('agenda')->orderBy('tanggal')->orderBy('id');

            $tahun = (int) $request->query('tahun', 0);
            $bulan = (int) $request->query('bulan', 0);
            if ($tahun > 0 && $bulan >= 1 && $bulan <= 12) {
                $prefix = sprintf('%04d-%02d', $tahun, $bulan);
                $startDate = "{$prefix}-01";
                $endDate = Carbon::parse($startDate)->endOfMonth()->toDateString();
                $query->where('tanggal', '>=', $startDate)->where('tanggal', '<=', $endDate);
            } elseif ($request->boolean('upcoming')) {
                $query->where('tanggal', '>=', now()->toDateString());
            }

            $limit = min(max((int) $request->query('limit', 50), 1), 100);
            $rows = $query->limit($limit)->get();

            return response()->json(['success' => true, 'data' => $rows]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController getAgenda error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Gagal mengambil agenda.', 'data' => []], 500);
        }
    }

    public function storeAgenda(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->canManageAgenda($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Anda tidak memiliki wewenang mengelola agenda.'], 403);
        }

        $request->validate([
            'judul' => 'required|string|max:200',
            'tanggal' => 'required|date',
            'deskripsi' => 'nullable|string',
            'waktu' => 'nullable|string|max:100',
            'lokasi' => 'nullable|string|max:200',
        ]);

        $now = now();
        $tanggalStr = Carbon::parse($request->input('tanggal'))->toDateString();
        $id = DB::table('agenda')->insertGetId([
            'judul' => trim((string) $request->input('judul')),
            'deskripsi' => $request->input('deskripsi'),
            'tanggal' => $tanggalStr,
            'waktu' => $request->input('waktu'),
            'lokasi' => $request->input('lokasi'),
            'dibuat_oleh' => $request->input('dibuat_oleh') ?: ($authUser->name ?? 'SDM'),
            'created_at' => $now,
        ]);

        $row = DB::table('agenda')->where('id', $id)->first();
        return response()->json(['success' => true, 'message' => 'Agenda berhasil disimpan.', 'data' => $row]);
    }

    public function deleteAgenda(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->canManageAgenda($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Anda tidak memiliki wewenang menghapus agenda.'], 403);
        }

        $deleted = DB::table('agenda')->where('id', (int) $id)->delete();
        if (! $deleted) {
            return response()->json(['success' => false, 'message' => 'Agenda tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Agenda berhasil dihapus.']);
    }

    public function getTasks(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        $userLevel = (string) ($authUser->userlevel ?? $authUser->role ?? '5');
        $dbRole = strtolower((string) ($authUser->role ?? ''));
        $isKspiOrAdmin = ($userLevel === '1') || in_array($dbRole, ['kspi', 'admin', 'direktur'], true);

        try {
            $query = DB::table('tasks')
                ->leftJoin('pengaduan_pegawai', 'tasks.pengaduan_id', '=', 'pengaduan_pegawai.id')
                ->where('tasks.is_active', true)
                ->select(
                    'tasks.*',
                    'pengaduan_pegawai.nomor_pengaduan as p_nomor_pengaduan',
                    'pengaduan_pegawai.nama_pegawai as p_nama_pegawai',
                    'pengaduan_pegawai.pihak_terlapor as p_pihak_terlapor',
                    'pengaduan_pegawai.anonim as p_anonim'
                )
                ->orderByDesc('tasks.created_at');

            if (! $isKspiOrAdmin) {
                $query->where('tasks.assigned_to', (string) $authUser->id);
            }

            $rows = $query->get()->map(function ($t) {
                $proof = is_string($t->proof_files)
                    ? (json_decode($t->proof_files, true) ?: [])
                    : (is_array($t->proof_files) ? $t->proof_files : []);
                return [
                    'id' => (int) $t->id,
                    'pengaduan_id' => $t->pengaduan_id !== null ? (int) $t->pengaduan_id : 0,
                    'assigned_to' => (string) ($t->assigned_to ?? ''),
                    'assigned_by' => $t->assigned_by,
                    'assigned_by_name' => $t->assigned_by_name,
                    'title' => (string) ($t->title ?? ''),
                    'category' => $t->category,
                    'description' => $t->description,
                    'status' => (string) ($t->status ?? 'Menunggu'),
                    'notes' => $t->notes,
                    'proof_files' => $proof,
                    'is_active' => (bool) ($t->is_active ?? true),
                    'created_at' => $t->created_at,
                    'updated_at' => $t->updated_at,
                    'pengaduan_pegawai' => $t->pengaduan_id ? [
                        'nomor_pengaduan' => $t->p_nomor_pengaduan,
                        'nama_pegawai' => ! empty($t->p_anonim) ? 'Anonim' : $t->p_nama_pegawai,
                        'pihak_terlapor' => $t->p_pihak_terlapor,
                    ] : null,
                ];
            });

            return response()->json(['success' => true, 'data' => $rows]);
        } catch (\Throwable $e) {
            Log::warning('ApiPegawaiController getTasks error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Gagal mengambil daftar tugas.', 'data' => []], 500);
        }
    }

    public function updateTaskStatusApi(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }

        $request->validate([
            'status' => 'required|in:Menunggu,Diproses,Selesai',
            'notes' => 'nullable|string',
            'proof_files' => 'nullable|array',
        ]);

        $task = DB::table('tasks')->where('id', (int) $id)->first();
        if (! $task) {
            return response()->json(['success' => false, 'message' => 'Tugas tidak ditemukan.'], 404);
        }

        $dbRole = strtolower((string) ($authUser->role ?? ''));
        $isOwner = (string) ($task->assigned_to ?? '') === (string) $authUser->id;
        if (! $isOwner && ! in_array($dbRole, ['kspi', 'admin', 'direktur'], true)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Anda tidak ditugaskan pada task ini.'], 403);
        }

        $now = now();
        $currentProof = is_string($task->proof_files) ? (json_decode($task->proof_files, true) ?: []) : [];
        $newProof = is_array($request->input('proof_files')) ? $request->input('proof_files') : [];
        $allProof = array_values(array_unique(array_merge($currentProof, $newProof)));
        $statusBaru = (string) $request->input('status');
        $notes = $request->input('notes') ?: $task->notes;

        DB::transaction(function () use ($id, $task, $statusBaru, $notes, $allProof, $now, $authUser, $dbRole) {
            DB::table('tasks')->where('id', (int) $id)->update([
                'status' => $statusBaru,
                'notes' => $notes,
                'proof_files' => json_encode($allProof),
                'updated_at' => $now,
            ]);

            if ($statusBaru === 'Selesai' && ! empty($task->pengaduan_id)) {
                $oleh = $authUser->name ?? $authUser->nama ?? 'Eksekutor';
                DB::table('pengaduan_pegawai')->where('id', (int) $task->pengaduan_id)->update([
                    'status' => 'menungguReviewKspi',
                    'hasil_investigasi' => $notes ?: 'Tugas investigasi diselesaikan oleh eksekutor.',
                    'updated_at' => $now,
                ]);
                DB::table('riwayat_status_pengaduan')->insert([
                    'pengaduan_id' => (int) $task->pengaduan_id,
                    'status' => 'menungguReviewKspi',
                    'status_lama' => 'investigasiBerjalan',
                    'oleh' => $oleh,
                    'role' => $dbRole ?: 'eksekutor',
                    'aksi' => 'Tugas investigasi diselesaikan oleh ' . $oleh,
                    'keterangan' => $notes,
                    'tanggal' => $now,
                    'created_at' => $now,
                ]);
            }
        });

        return response()->json(['success' => true, 'message' => 'Status tugas berhasil diperbarui.']);
    }

    public function storeDokumen(Request $request)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->isSdmOrAdmin($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Hanya SDM/Admin yang dapat mengunggah dokumen.'], 403);
        }

        $request->validate([
            'pegawai_id' => 'nullable|string|max:100',
            'judul' => 'required|string|max:255',
            'kategori' => 'required|string|max:100',
            'file_url' => 'required|string',
            'file_nama' => 'required|string|max:255',
            'diunggah_oleh' => 'nullable|string|max:150',
            'nomor' => 'nullable|string|max:150',
            'tgl_terbit' => 'nullable|date',
        ]);

        $rawPegawaiId = trim((string) ($request->input('pegawai_id') ?? ''));
        $targetPegawaiId = null;
        if ($rawPegawaiId !== '') {
            if (\Illuminate\Support\Str::isUuid($rawPegawaiId)) {
                $targetPegawaiId = $rawPegawaiId;
            } else {
                $targetPegawaiId = DB::table('pegawai')->where('nik', $rawPegawaiId)->value('id');
                if (empty($targetPegawaiId)) {
                    return response()->json(['success' => false, 'message' => 'Pegawai tujuan tidak ditemukan.'], 422);
                }
            }
        }

        $createdAt = $request->filled('tgl_terbit')
            ? Carbon::parse((string) $request->input('tgl_terbit'))
            : now();

        $id = DB::table('dokumen_pegawai')->insertGetId([
            'pegawai_id' => $targetPegawaiId,
            'judul' => trim((string) $request->input('judul')),
            'kategori' => trim((string) $request->input('kategori')),
            'file_url' => (string) $request->input('file_url'),
            'file_nama' => trim((string) $request->input('file_nama')),
            'diunggah_oleh' => trim((string) ($request->input('diunggah_oleh') ?: ($authUser->name ?? 'Admin SDM'))),
            'nomor' => $request->filled('nomor') ? trim((string) $request->input('nomor')) : null,
            'created_at' => $createdAt,
        ]);

        $row = DB::table('dokumen_pegawai')->where('id', $id)->first();

        return response()->json([
            'success' => true,
            'message' => 'Dokumen berhasil disimpan.',
            'data' => $row,
        ]);
    }

    public function deleteDokumen(Request $request, $id)
    {
        $authUser = $request->attributes->get('auth_user');
        if (! $authUser) {
            return response()->json(['success' => false, 'message' => 'Autentikasi gagal.'], 401);
        }
        if (! $this->isSdmOrAdmin($authUser)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak: Hanya SDM/Admin yang dapat menghapus dokumen.'], 403);
        }

        $deleted = DB::table('dokumen_pegawai')->where('id', (int) $id)->delete();
        if (! $deleted) {
            return response()->json(['success' => false, 'message' => 'Dokumen tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'message' => 'Dokumen berhasil dihapus.']);
    }
}
