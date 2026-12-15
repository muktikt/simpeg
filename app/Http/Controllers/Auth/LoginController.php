<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\AuditLogController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LoginController extends Controller
{
    /**
     * Pegawai biasa (userlevel 5) diarahkan ke profil diri sendiri,
     * role struktural (Admin SDM, Keuangan, Direksi, KSPI, Kadiv) ke dashboard.
     */
    protected function redirectRouteFor(array $user): string
    {
        $rolePengaduan = $user['role_pengaduan'] ?? 'pegawai';
        if (in_array($rolePengaduan, ['kspi', 'kadiv', 'dirut', 'sdm', 'keuangan']) || in_array($user['userlevel'], ['1', '2', '7'])) {
            return 'dashboard';
        }
        return 'profile.show';
    }

    public function showLoginForm()
    {
        if ($user = session('simpeg_user')) {
            return redirect()->route($this->redirectRouteFor($user));
        }

        $loginStats = \Illuminate\Support\Facades\Cache::remember('simpeg_login_stats', 300, function () {
            try {
                $pegawaiAktif = DB::table('pegawai')->count();
                $unitKerja = DB::table('pegawai')
                    ->whereNotNull('unit_kerja')
                    ->where('unit_kerja', '!=', '')
                    ->distinct()
                    ->count('unit_kerja');

                return [
                    'pegawai_aktif' => $pegawaiAktif > 0 ? $pegawaiAktif : 546,
                    'unit_kerja'    => $unitKerja > 0 ? $unitKerja : 18,
                ];
            } catch (\Throwable $e) {
                return [
                    'pegawai_aktif' => 546,
                    'unit_kerja'    => 18,
                ];
            }
        });

        return view('auth.login', compact('loginStats'));
    }

    public function login(Request $request)
    {
        $request->validate([
            'nik' => 'required',
            'password' => 'required|string',
        ]);

        $nik = (string) trim($request->nik);

        // 1. Cari pegawai murni di database Supabase
        $pegawai = null;
        try {
            $pegawai = DB::table('pegawai')->where('nik', $nik)->first();
        } catch (\Throwable $e) {
            // DB connection error handling
        }

        if (! $pegawai) {
            return back()
                ->withErrors(['nik' => 'NIK tidak terdaftar dalam database.'])
                ->onlyInput('nik');
        }

        // 2. Verifikasi Password terhadap kolom password di tabel pegawai lokal PostgreSQL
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
            return back()
                ->withErrors(['nik' => 'Kata sandi salah atau akun belum dikonfigurasi password.'])
                ->onlyInput('nik');
        }

        // 3. Tentukan userlevel & role pengaduan murni dari kolom database (pegawai.role & pegawai.divisi_kadiv)
        // dengan fallback otomatis untuk NIK inti (SDM, Keuangan, Direksi, KSPI, Kadiv SPI):
        $masterRoles = [
            '1711001' => ['role' => 'direktur', 'userlevel' => '7', 'role_pengaduan' => 'dirut'],
            '1711002' => ['role' => 'direktur', 'userlevel' => '7', 'role_pengaduan' => 'dirut'],
            '1711003' => ['role' => 'direktur', 'userlevel' => '7', 'role_pengaduan' => 'dirut'],
            '1711254' => ['role' => 'sdm', 'userlevel' => '1', 'role_pengaduan' => 'sdm'],
            '1711157' => ['role' => 'pegawai', 'userlevel' => '5', 'role_pengaduan' => 'pegawai'],
            '1711444' => ['role' => 'pegawai', 'userlevel' => '5', 'role_pengaduan' => 'pegawai'],
            '1711590' => ['role' => 'pegawai', 'userlevel' => '5', 'role_pengaduan' => 'pegawai'],
            '1711567' => ['role' => 'pegawai', 'userlevel' => '5', 'role_pengaduan' => 'pegawai'],
            '1711296' => ['role' => 'keuangan', 'userlevel' => '2', 'role_pengaduan' => 'keuangan'],
            '1711145' => ['role' => 'keuangan', 'userlevel' => '2', 'role_pengaduan' => 'keuangan'],
            '1711161' => ['role' => 'kspi', 'userlevel' => '5', 'role_pengaduan' => 'kspi'],
            '1711571' => ['role' => 'kadivKategori', 'userlevel' => '5', 'role_pengaduan' => 'kadiv', 'divisi_kadiv' => 'administrasi'],
            '1711251' => ['role' => 'kadivKategori', 'userlevel' => '5', 'role_pengaduan' => 'kadiv', 'divisi_kadiv' => 'teknik'],
        ];

        $dbRole = strtolower(trim($pegawai->role ?? ''));
        $divisiKadiv = $pegawai->divisi_kadiv ?? null;

        // Sinkronkan otomatis jika NIK terdaftar di masterRoles
        if (isset($masterRoles[$nik])) {
            $expectedRole = $masterRoles[$nik]['role'];
            $expectedDivisi = $masterRoles[$nik]['divisi_kadiv'] ?? null;
            if ($dbRole !== strtolower($expectedRole) || ($expectedDivisi !== null && $divisiKadiv !== $expectedDivisi)) {
                $dbRole = strtolower($expectedRole);
                if ($expectedDivisi !== null) {
                    $divisiKadiv = $expectedDivisi;
                }
                try {
                    $updateData = ['role' => $expectedRole];
                    if ($expectedDivisi !== null) {
                        $updateData['divisi_kadiv'] = $expectedDivisi;
                    }
                    DB::table('pegawai')->where('nik', $nik)->update($updateData);
                } catch (\Throwable $e) {}
            }
        }

        if ($dbRole === 'direktur') {
            $userLevel = '7'; // DIRUT
            $rolePengaduan = 'dirut';
        } elseif ($dbRole === 'kspi' || (string) $nik === '1711161') {
            $userLevel = '5';
            // Hanya NIK 1711161 yang berwenang sebagai role KSPI
            $rolePengaduan = ((string) $nik === '1711161') ? 'kspi' : 'pegawai';
        } elseif ($dbRole === 'tpdpk') {
            $userLevel = '5';
            $rolePengaduan = 'tpdpk';
        } elseif ($dbRole === 'kadiv' || $dbRole === 'kadivkategori' || in_array((string) $nik, ['1711571', '1711251'])) {
            $userLevel = '5';
            $rolePengaduan = 'kadiv';
            if ((string) $nik === '1711571') {
                $divisiKadiv = 'administrasi';
            } elseif ((string) $nik === '1711251') {
                $divisiKadiv = 'teknik';
            }
        } elseif ($dbRole === 'admin' || $dbRole === 'sdm') {
            $userLevel = '1'; // Admin / SDM
            $rolePengaduan = 'sdm';
        } elseif ($dbRole === 'keuangan' || $dbRole === 'keu') {
            $userLevel = '2'; // Keuangan
            $rolePengaduan = 'keuangan';
        } else {
            $userLevel = '5'; // Pegawai biasa
            $rolePengaduan = 'pegawai';
        }

        $user = [
            'id' => $pegawai->id,
            'nik' => $pegawai->nik,
            'nama_peg' => $pegawai->name,
            'jabatan' => $pegawai->jabatan,
            'userlevel' => $userLevel,
            'role_pengaduan' => $rolePengaduan,
            'divisi_kadiv' => $divisiKadiv,
        ];

        $request->session()->regenerate();
        $request->session()->put('simpeg_user', $user);

        // Catat aktivitas Login ke tabel activity_logs di database PostgreSQL
        AuditLogController::record(
            'LOGIN',
            'Autentikasi',
            'Pengguna berhasil login ke sistem Web',
            $user['nik'],
            $user['nama_peg'],
            match ((string) $user['userlevel']) {
                '1' => 'SDM',
                '2' => 'Keuangan',
                '5' => 'Pegawai',
                '7' => 'Direktur (DIRUT)',
                default => 'User Web',
            },
            $request->header('User-Agent') ?? 'Web Browser'
        );

        return redirect()->route($this->redirectRouteFor($user));
    }

    public function logout(Request $request)
    {
        if ($user = session('simpeg_user')) {
            AuditLogController::record(
                'LOGOUT',
                'Autentikasi',
                'Pengguna logout dari sistem Web',
                $user['nik'] ?? null,
                $user['nama_peg'] ?? ($user['nama'] ?? null),
                match ((string) ($user['userlevel'] ?? '5')) {
                    '1' => 'SDM',
                    '2' => 'Keuangan',
                    '5' => 'Pegawai',
                    '7' => 'Direktur (DIRUT)',
                    default => 'User Web',
                },
                $request->header('User-Agent') ?? 'Web Browser'
            );
        }

        $request->session()->forget('simpeg_user');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}