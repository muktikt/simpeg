<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Http\Controllers\Concerns\HandlesExcelImport;

class AbsensiController extends Controller
{
    use HandlesExcelImport;
    /**
     * Data presensi/rekap keterlambatan bulanan terintegrasi langsung dengan tabel attendance di PostgreSQL,
     * disamakan format kolom & rumusnya dengan SIMPEG Lama (set_absensi_pegawai.php & Excel Kantor):
     *   07.30 - 08.00 (telat_a: 3%), 08.01 - 08.30 (telat_b: 5%), 08.31 - 09.00 (telat_c: 8%),
     *   > 09.00 (telat_d: 10%), Pulang Sblm 16.00 (pulang_cepat: 2%), No In-Out (no_in_out: 10%),
     *   Apel Hari Besar (apel_hari_besar: +5%).
     */
    public const BULAN = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public static function decodeBulanLabelMeta(?string $bulanLabel, int $bulan, int $tahun): array
    {
        $meta = [];
        $str = trim((string) $bulanLabel);
        if ($str !== '' && str_starts_with($str, '{')) {
            $dec = json_decode($str, true);
            if (is_array($dec)) {
                $meta = $dec;
            }
        }

        $namaBulan = self::BULAN[$bulan] ?? "Bulan {$bulan}";
        $meta['label'] = $meta['label'] ?? "{$namaBulan} {$tahun}";
        $meta['tgl_rekap_absen'] = $meta['tgl_rekap_absen'] ?? null;
        $meta['telat_a'] = (int) ($meta['telat_a'] ?? 0);
        $meta['telat_b'] = (int) ($meta['telat_b'] ?? 0);
        $meta['telat_c'] = (int) ($meta['telat_c'] ?? 0);
        $meta['telat_d'] = (int) ($meta['telat_d'] ?? 0);
        $meta['pulang_cepat'] = (int) ($meta['pulang_cepat'] ?? 0);
        $meta['no_in_out'] = (int) ($meta['no_in_out'] ?? 0);
        $meta['apel_hari_besar'] = (int) ($meta['apel_hari_besar'] ?? 0);
        $meta['has_detail'] = array_key_exists('telat_a', $dec ?? []);

        return $meta;
    }

    public static function encodeBulanLabelMeta(int $bulan, int $tahun, array $detail): string
    {
        $namaBulan = self::BULAN[$bulan] ?? "Bulan {$bulan}";
        return json_encode([
            'label' => "{$namaBulan} {$tahun}",
            'tgl_rekap_absen' => $detail['tgl_rekap_absen'] ?? sprintf('%04d-%02d-01', $tahun, $bulan),
            'telat_a' => (int) ($detail['telat_a'] ?? 0),
            'telat_b' => (int) ($detail['telat_b'] ?? 0),
            'telat_c' => (int) ($detail['telat_c'] ?? 0),
            'telat_d' => (int) ($detail['telat_d'] ?? 0),
            'pulang_cepat' => (int) ($detail['pulang_cepat'] ?? 0),
            'no_in_out' => (int) ($detail['no_in_out'] ?? 0),
            'apel_hari_besar' => (int) ($detail['apel_hari_besar'] ?? 0),
        ]);
    }

    protected function all(): array
    {
        try {
            $rows = \Illuminate\Support\Facades\DB::table('attendance')
                ->leftJoin('pegawai', 'attendance.pegawai_id', '=', 'pegawai.id')
                ->select(
                    'attendance.*',
                    'pegawai.nik as p_nik',
                    'pegawai.name as p_name',
                    'pegawai.jabatan as p_jabatan',
                    'pegawai.unit_kerja as p_unit_kerja'
                )
                ->orderBy('attendance.id', 'asc')
                ->get();
            if ($rows->isNotEmpty()) {
                return $rows->map(function ($r) {
                    $arr = (array) $r;
                    $p = $this->pegawaiById($arr['pegawai_id'] ?? null);
                    $bulan = (int) ($arr['bulan'] ?? now()->month);
                    $tahun = (int) ($arr['tahun'] ?? now()->year);
                    $meta = self::decodeBulanLabelMeta($arr['bulan_label'] ?? null, $bulan, $tahun);

                    $telatCol = (int) ($arr['telat'] ?? 0);
                    $telatA = $meta['has_detail'] ? $meta['telat_a'] : $telatCol;
                    $telatB = $meta['telat_b'];
                    $telatC = $meta['telat_c'];
                    $telatD = $meta['telat_d'];
                    $pulangCepat = $meta['pulang_cepat'];
                    $noInOut = $meta['no_in_out'];
                    $apelHariBesar = $meta['apel_hari_besar'];

                    $arr['db_pegawai_id'] = $r->pegawai_id;
                    $arr['pegawai_id'] = $p['id'] ?? $arr['pegawai_id'];
                    $arr['nik'] = $arr['p_nik'] ?? $p['nik'] ?? '-';
                    $arr['nama'] = $arr['p_name'] ?? $p['nama'] ?? '-';
                    $arr['jabatan'] = $arr['p_jabatan'] ?? $p['jabatan'] ?? '-';
                    $arr['unit_kerja'] = $arr['p_unit_kerja'] ?? $p['unit_kerja'] ?? '-';
                    $arr['bulan_label_text'] = $meta['label'];
                    $arr['tgl_rekap_absen'] = $meta['tgl_rekap_absen'] ?: (! empty($arr['created_at']) ? substr((string) $arr['created_at'], 0, 10) : sprintf('%04d-%02d-01', $tahun, $bulan));
                    $arr['hari_kerja'] = (int) cache()->get('simpeg_hari_kerja', 25);
                    $arr['hadir'] = (int) ($arr['hadir'] ?? 0);
                    $arr['telat_a'] = $telatA;
                    $arr['telat_b'] = $telatB;
                    $arr['telat_c'] = $telatC;
                    $arr['telat_d'] = $telatD;
                    $arr['pulang_cepat'] = $pulangCepat;
                    $arr['no_in_out'] = $noInOut;
                    $arr['apel_hari_besar'] = $apelHariBesar;
                    $arr['telat'] = $telatA + $telatB + $telatC + $telatD + $pulangCepat + $noInOut;
                    $arr['izin'] = (int) ($arr['izin'] ?? 0);
                    $arr['sakit'] = 0;
                    $arr['alpha'] = $arr['telat'];
                    $arr['keterangan'] = '-';
                    return $arr;
                })->toArray();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DB read attendance failed: ' . $e->getMessage());
        }

        return [];
    }

    protected function pegawaiList(): array
    {
        // Pegawai berstatus Pensiun (PN) tidak ditampilkan di dropdown pilih pegawai.
        return collect(app(PegawaiController::class)->all())->where('status_peg', '!=', 'PN')->values()->all();
    }

    protected function pegawaiById(mixed $id): ?array
    {
        if (! $id) {
            return null;
        }

        return collect($this->pegawaiList())->first(function ($p) use ($id) {
            return (string) ($p['id'] ?? '') === (string) $id
                || (string) ($p['db_id'] ?? '') === (string) $id
                || (string) ($p['nik'] ?? '') === (string) $id;
        });
    }

    /**
     * Gabungkan data absensi dengan nama/NIK/unit kerja pegawai (kayak JOIN di SQL asli).
     */
    protected function withPegawai(array $rows): array
    {
        return collect($rows)->map(function ($row) {
            $p = $this->pegawaiById($row['pegawai_id']);
            if ($p) {
                $row['nik'] = $p['nik'] ?? $row['nik'];
                $row['nama'] = $p['nama'] ?? $row['nama'];
                $row['jabatan'] = $p['jabatan'] ?? ($row['jabatan'] ?? '-');
                $row['unit_kerja'] = $p['unit_kerja'] ?? $row['unit_kerja'];
            }

            return $row;
        })->all();
    }

    /**
     * SET Hari Kerja - disamakan dengan sistem lama (set_hari_kerja.php).
     */
    public function hariKerjaEdit()
    {
        $hariKerja = cache()->get('simpeg_hari_kerja', 25);

        return view('absensi.hari-kerja', compact('hariKerja'));
    }

    public function hariKerjaUpdate(Request $request)
    {
        $validated = $request->validate([
            'hari_kerja' => 'required|integer|min:1|max:31',
        ]);

        cache()->forever('simpeg_hari_kerja', $validated['hari_kerja']);

        return redirect()->route('absensi.hari-kerja')->with('success', 'Hari kerja berhasil diperbarui.');
    }

    public function index(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);

        // Urutkan sesuai urutan input/import (id ASC) agar sama persis dengan urutan baris di Excel
        $absensi = collect($this->withPegawai($this->all()))
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->sortBy('id')
            ->values();

        return view('absensi.index', [
            'absensi' => $absensi,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'bulanList' => self::BULAN,
        ]);
    }

    public function create(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);

        return view('absensi.create', [
            'pegawaiList' => $this->pegawaiList(),
            'bulanList' => self::BULAN,
            'bulan' => $bulan,
            'tahun' => $tahun,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateData($request);

        $pegawai = $this->pegawaiById($validated['pegawai_id']);
        $dbPegId = $pegawai['db_id'] ?? null;
        if (! $dbPegId && ! empty($validated['pegawai_id'])) {
            $dbRow = \Illuminate\Support\Facades\DB::table('pegawai')
                ->where('id', $validated['pegawai_id'])
                ->orWhere('nik', (string) $validated['pegawai_id'])
                ->first();
            $dbPegId = $dbRow?->id;
        }

        if ($dbPegId) {
            try {
                $hariKerja = (int) cache()->get('simpeg_hari_kerja', 25);
                $noInOut = (int) ($validated['no_in_out'] ?? 0);
                $totalTelat = (int) $validated['telat_a']
                    + (int) $validated['telat_b']
                    + (int) $validated['telat_c']
                    + (int) $validated['telat_d']
                    + (int) $validated['pulang_cepat']
                    + $noInOut;

                $encodedMeta = self::encodeBulanLabelMeta((int) $validated['bulan'], (int) $validated['tahun'], [
                    'tgl_rekap_absen' => $validated['tgl_rekap_absen'] ?? now()->toDateString(),
                    'telat_a' => $validated['telat_a'],
                    'telat_b' => $validated['telat_b'],
                    'telat_c' => $validated['telat_c'],
                    'telat_d' => $validated['telat_d'],
                    'pulang_cepat' => $validated['pulang_cepat'],
                    'no_in_out' => $noInOut,
                    'apel_hari_besar' => $validated['apel_hari_besar'] ?? 0,
                ]);

                $hadirCount = max(0, $hariKerja - $noInOut);
                $bulanLabel = self::BULAN[(int) $validated['bulan']] ?? ('Bulan ' . (int) $validated['bulan']);

                $existing = \Illuminate\Support\Facades\DB::table('attendance')
                    ->where('pegawai_id', $dbPegId)
                    ->where('bulan', (int) $validated['bulan'])
                    ->where('tahun', (int) $validated['tahun'])
                    ->first();

                if ($existing) {
                    \Illuminate\Support\Facades\DB::table('attendance')->where('id', $existing->id)->update([
                        'bulan_label' => $encodedMeta,
                        'hadir' => $hadirCount,
                        'telat' => $totalTelat,
                        'izin' => 0,
                    ]);
                } else {
                    \Illuminate\Support\Facades\DB::table('attendance')->insert([
                        'pegawai_id' => $dbPegId,
                        'tahun' => (int) $validated['tahun'],
                        'bulan' => (int) $validated['bulan'],
                        'bulan_label' => $encodedMeta,
                        'hadir' => $hadirCount,
                        'telat' => $totalTelat,
                        'izin' => 0,
                        'created_at' => now(),
                    ]);
                }

                $targetNik = $pegawai['nik'] ?? \Illuminate\Support\Facades\DB::table('pegawai')->where('id', $dbPegId)->value('nik');
                if ($targetNik && class_exists(\App\Services\OneSignalService::class)) {
                    \App\Services\OneSignalService::kirimNotifikasiPegawai(
                        $targetNik,
                        'Rekap Absensi Dicatat',
                        "Rekap absensi periode {$bulanLabel} {$validated['tahun']} (Hadir: {$hadirCount} hari) telah dicatat oleh SDM.",
                        ['type' => 'absensi', 'bulan' => "{$bulanLabel} {$validated['tahun']}"]
                    );
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('DB insert attendance failed: ' . $e->getMessage());
            }
        }

        return redirect()->route('absensi.index', ['bulan' => $validated['bulan'], 'tahun' => $validated['tahun']])
            ->with('success', 'Data absensi berhasil disimpan ke database.');
    }

    public function edit(int $id)
    {
        $absensi = collect($this->all())->firstWhere('id', $id);
        abort_if(! $absensi, 404);

        return view('absensi.edit', [
            'absensi' => $absensi,
            'pegawaiList' => $this->pegawaiList(),
            'bulanList' => self::BULAN,
        ]);
    }

    public function update(Request $request, int $id)
    {
        $validated = $this->validateData($request);

        $pegawai = $this->pegawaiById($validated['pegawai_id']);
        $dbPegId = $pegawai['db_id'] ?? null;
        if (! $dbPegId && ! empty($validated['pegawai_id'])) {
            $dbRow = \Illuminate\Support\Facades\DB::table('pegawai')
                ->where('id', $validated['pegawai_id'])
                ->orWhere('nik', (string) $validated['pegawai_id'])
                ->first();
            $dbPegId = $dbRow?->id;
        }

        try {
            $hariKerja = (int) cache()->get('simpeg_hari_kerja', 25);
            $noInOut = (int) ($validated['no_in_out'] ?? 0);
            $totalTelat = (int) $validated['telat_a']
                + (int) $validated['telat_b']
                + (int) $validated['telat_c']
                + (int) $validated['telat_d']
                + (int) $validated['pulang_cepat']
                + $noInOut;

            $encodedMeta = self::encodeBulanLabelMeta((int) $validated['bulan'], (int) $validated['tahun'], [
                'tgl_rekap_absen' => $validated['tgl_rekap_absen'] ?? sprintf('%04d-%02d-01', $validated['tahun'], $validated['bulan']),
                'telat_a' => $validated['telat_a'],
                'telat_b' => $validated['telat_b'],
                'telat_c' => $validated['telat_c'],
                'telat_d' => $validated['telat_d'],
                'pulang_cepat' => $validated['pulang_cepat'],
                'no_in_out' => $noInOut,
                'apel_hari_besar' => $validated['apel_hari_besar'] ?? 0,
            ]);

            \Illuminate\Support\Facades\DB::table('attendance')->where('id', $id)->update([
                'pegawai_id' => $dbPegId ?: \Illuminate\Support\Facades\DB::raw('pegawai_id'),
                'tahun' => (int) $validated['tahun'],
                'bulan' => (int) $validated['bulan'],
                'bulan_label' => $encodedMeta,
                'hadir' => max(0, $hariKerja - $noInOut),
                'telat' => $totalTelat,
            ]);

            $resolvedPegId = $dbPegId ?: \Illuminate\Support\Facades\DB::table('attendance')->where('id', $id)->value('pegawai_id');
            $targetNik = $pegawai['nik'] ?? ($resolvedPegId ? \Illuminate\Support\Facades\DB::table('pegawai')->where('id', $resolvedPegId)->value('nik') : null);
            if ($targetNik && class_exists(\App\Services\OneSignalService::class)) {
                \App\Services\OneSignalService::kirimNotifikasiPegawai(
                    $targetNik,
                    'Rekap Absensi Diperbarui',
                    "Rekap absensi periode {$bulanLabel} {$validated['tahun']} (Hadir: {$validated['hadir']} hari) telah diperbarui oleh SDM.",
                    ['type' => 'absensi', 'bulan' => "{$bulanLabel} {$validated['tahun']}"]
                );
            }
        } catch (\Throwable $e) {}

        return redirect()->route('absensi.index', ['bulan' => $validated['bulan'], 'tahun' => $validated['tahun']])
            ->with('success', 'Data absensi berhasil diperbarui.');
    }

    public function destroy(Request $request, int $id)
    {
        $item = collect($this->all())->firstWhere('id', $id);
        $bulan = $request->input('bulan', $request->query('bulan', $item['bulan'] ?? null));
        $tahun = $request->input('tahun', $request->query('tahun', $item['tahun'] ?? null));

        try {
            \Illuminate\Support\Facades\DB::table('attendance')->where('id', $id)->delete();
        } catch (\Throwable $e) {}

        $params = [];
        if ($bulan) {
            $params['bulan'] = $bulan;
        }
        if ($tahun) {
            $params['tahun'] = $tahun;
        }

        return redirect()->route('absensi.index', $params)->with('success', 'Data absensi berhasil dihapus.');
    }

    public function destroyAll(Request $request)
    {
        $bulan = $request->input('bulan');
        $tahun = $request->input('tahun');

        $deletedCount = 0;
        try {
            $query = \Illuminate\Support\Facades\DB::table('attendance');
            if ($bulan) {
                $query->where('bulan', (int) $bulan);
            }
            if ($tahun) {
                $query->where('tahun', (int) $tahun);
            }
            $deletedCount = $query->delete();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Destroy all attendance failed: ' . $e->getMessage());
        }

        $params = [];
        if ($bulan) {
            $params['bulan'] = (int) $bulan;
        }
        if ($tahun) {
            $params['tahun'] = (int) $tahun;
        }

        return redirect()->route('absensi.index', $params)->with('success', "{$deletedCount} data absensi berhasil dihapus semuanya.");
    }

    /**
     * Halaman laporan rekap absensi (menggabungkan jam keterlambatan + rekap ketidakhadiran dari Prestasi jika ada,
     * persis seperti cetak_laporan_absensi.php di SIMPEG Lama).
     */
    public function laporan(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);
        $prefix = sprintf('%04d-%02d', $tahun, $bulan);
        $monthPadded = str_pad($bulan, 2, '0', STR_PAD_LEFT);

        $prestasiByPegId = [];
        try {
            $pRows = \Illuminate\Support\Facades\DB::table('prestasi')
                ->where(function ($q) use ($prefix, $tahun, $bulan, $monthPadded) {
                    $q->where('tanggal', 'like', "$prefix%")
                      ->orWhere('tanggal', 'like', "%$tahun-$monthPadded-%")
                      ->orWhere('tanggal', 'like', "%$tahun-$bulan-%");
                })
                ->get();
            foreach ($pRows as $pr) {
                $prestasiByPegId[$pr->pegawai_id] = json_decode($pr->keterangan ?? '{}', true) ?: [];
            }
        } catch (\Throwable $e) {}

        $absensi = collect($this->withPegawai($this->all()))
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->map(function ($a) use ($prestasiByPegId) {
                $pMeta = $prestasiByPegId[$a['db_pegawai_id'] ?? ''] ?? [];
                $a['alpha_pres'] = (int) ($pMeta['alpha'] ?? 0);
                $a['izin_ket'] = (int) ($pMeta['izin_ket'] ?? 0);
                $a['izin_non_ket'] = (int) ($pMeta['izin_non_ket'] ?? 0);
                $a['sakit_ket'] = (int) ($pMeta['sakit_ket'] ?? 0);
                $a['sakit_non_ket'] = (int) ($pMeta['sakit_non_ket'] ?? 0);
                $a['dinas_luar'] = (int) ($pMeta['dinas_luar'] ?? 0);
                $a['cuti'] = (int) ($pMeta['cuti'] ?? 0);
                return $a;
            })
            ->sortBy('id')
            ->values();

        $rekap = [
            'total_pegawai' => $absensi->count(),
            'total_telat_a' => $absensi->sum('telat_a'),
            'total_telat_b' => $absensi->sum('telat_b'),
            'total_telat_c' => $absensi->sum('telat_c'),
            'total_telat_d' => $absensi->sum('telat_d'),
            'total_pulang_cepat' => $absensi->sum('pulang_cepat'),
            'total_no_in_out' => $absensi->sum('no_in_out'),
        ];

        return view('absensi.laporan', [
            'absensi' => $absensi,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'bulanList' => self::BULAN,
            'rekap' => $rekap,
        ]);
    }

    /**
     * Unduh Template Excel / CSV Absensi Pegawai (Sesuai format Excel Kantor / SIMPEG Lama).
     */
    public function downloadTemplate(Request $request)
    {
        $bulan = (int) $request->get('bulan', now()->month);
        $tahun = (int) $request->get('tahun', now()->year);
        $bulanNama = self::BULAN[$bulan] ?? 'Bulan_' . $bulan;

        $pegawaiList = $this->pegawaiList();
        $filename = "Template_Absensi_Pegawai_{$bulanNama}_{$tahun}.csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $columns = [
            'NO', 'NIK', 'NAMA PEG', '07.30 - 08.00', '08.01 - 08.30',
            '08.31 - 09.00', '>09.00', 'PULANG SBLM 16.00', 'NO IN - OUT', 'APEL HARI BESAR'
        ];

        $callback = function () use ($columns, $pegawaiList) {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $columns);

            $no = 1;
            foreach ($pegawaiList as $p) {
                fputcsv($handle, [
                    $no++,
                    $p['nik'] ?? '',
                    $p['nama'] ?? '',
                    0,
                    0,
                    0,
                    0,
                    0,
                    0,
                    0,
                ]);
            }
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Helper publik untuk mengimpor baris-baris tabel Absensi (dipakai oleh AbsensiController maupun PrestasiController
     * saat mengunggah 1 file Excel gabungan 2 sheet/2 tabel).
     */
    public function importRowsArray(array $rows, int $bulan, int $tahun, string $mode = 'update'): array
    {
        $headerMap = $this->extractHeaderMap($rows, [
            '07.30_-_08.00', '07.31_-_08.00', '08.01_-_08.30', 'no_in_-_out', 'no_in-out',
            'hadir', 'hari_kerja',
        ]);

        if (! $headerMap || ! isset($headerMap['nik'])) {
            return ['imported' => 0, 'updated' => 0, 'found' => false];
        }

        $colNik = $headerMap['nik'];
        $colHariKerja = $this->findHeaderCol($headerMap, ['hari_kerja', 'hk']);
        $colHadir = $this->findHeaderCol($headerMap, ['hadir', 'jml_hadir']);
        $colSakit = $this->findHeaderCol($headerMap, ['sakit', 's']);
        $colIzin = $this->findHeaderCol($headerMap, ['izin', 'i']);
        $colAlpha = $this->findHeaderCol($headerMap, ['alpha', 'telat', 'alpa']);

        $colTelatA = $this->findHeaderCol($headerMap, ['07.30_-_08.00', '07.31_-_08.00', '07300800', '07310800', 'telat_a']);
        $colTelatB = $this->findHeaderCol($headerMap, ['08.01_-_08.30', '08010830', 'telat_b']);
        $colTelatC = $this->findHeaderCol($headerMap, ['08.31-_09.00', '08.31_-_09.00', '08310900', 'telat_c']);
        $colTelatD = $this->findHeaderCol($headerMap, ['>09.00', '>_09.00', '>_09.01', '>09.01', '0900', '0901', 'telat_d']);
        $colPulangCepat = $this->findHeaderCol($headerMap, ['pulang_sblm_16.00', 'pulangsblm1600', 'pulang_cepat', 'pc']);
        $colNoInOut = $this->findHeaderCol($headerMap, ['no_in_-_out', 'no_in-out', 'no_in_out', 'noinout', 'ta']);
        $colApel = $this->findHeaderCol($headerMap, ['apel_hari_besar', 'apel', 'ahb']);

        $isTelatFormat = ($colTelatA !== null || $colTelatB !== null || $colTelatC !== null || $colTelatD !== null || $colNoInOut !== null);
        if (! $isTelatFormat && $colHadir === null) {
            return ['imported' => 0, 'updated' => 0, 'found' => false];
        }

        $hariKerjaDefault = (int) cache()->get('simpeg_hari_kerja', 25);
        $pegawaiDbMap = \Illuminate\Support\Facades\DB::table('pegawai')->pluck('id', 'nik')->all();

        $existingRows = \Illuminate\Support\Facades\DB::table('attendance')
            ->where('bulan', $bulan)
            ->where('tahun', $tahun)
            ->get()
            ->keyBy('pegawai_id');

        $importedCount = 0;
        $updatedCount = 0;
        $now = now();
        $tglDefault = sprintf('%04d-%02d-01', $tahun, $bulan);

        foreach ($rows as $r) {
            $rawNik = (string) ($r[$colNik] ?? '');
            $nik = $this->normalizeNik($rawNik, $pegawaiDbMap);
            if (empty($nik)) {
                continue;
            }

            $dbPegId = $pegawaiDbMap[$nik] ?? ($pegawaiDbMap['TEMP' . $nik] ?? null);
            if (! $dbPegId) {
                continue;
            }

            if ($isTelatFormat) {
                $tA = $colTelatA !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colTelatA] ?? '0')) : 0;
                $tB = $colTelatB !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colTelatB] ?? '0')) : 0;
                $tC = $colTelatC !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colTelatC] ?? '0')) : 0;
                $tD = $colTelatD !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colTelatD] ?? '0')) : 0;
                $pCepat = $colPulangCepat !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colPulangCepat] ?? '0')) : 0;
                $noIo = $colNoInOut !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colNoInOut] ?? '0')) : 0;
                $apel = $colApel !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colApel] ?? '0')) : 0;

                $totalTelatKali = $tA + $tB + $tC + $tD + $pCepat + $noIo;
                $hkRow = $colHariKerja !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colHariKerja] ?? (string) $hariKerjaDefault)) : $hariKerjaDefault;
                $hadir = max(0, $hkRow - $noIo);
                $izinTotal = 0;

                $encodedMeta = self::encodeBulanLabelMeta($bulan, $tahun, [
                    'tgl_rekap_absen' => $tglDefault,
                    'telat_a' => $tA,
                    'telat_b' => $tB,
                    'telat_c' => $tC,
                    'telat_d' => $tD,
                    'pulang_cepat' => $pCepat,
                    'no_in_out' => $noIo,
                    'apel_hari_besar' => $apel,
                ]);
            } else {
                $hadir = $colHadir !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colHadir] ?? '0')) : 0;
                $sakit = $colSakit !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colSakit] ?? '0')) : 0;
                $izin = $colIzin !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colIzin] ?? '0')) : 0;
                $alpha = $colAlpha !== null ? (int) preg_replace('/[^0-9]/', '', (string) ($r[$colAlpha] ?? '0')) : 0;
                $totalTelatKali = $alpha;
                $izinTotal = $izin + $sakit;

                $encodedMeta = self::encodeBulanLabelMeta($bulan, $tahun, [
                    'tgl_rekap_absen' => $tglDefault,
                    'telat_a' => $alpha,
                    'telat_b' => 0,
                    'telat_c' => 0,
                    'telat_d' => 0,
                    'pulang_cepat' => 0,
                    'no_in_out' => 0,
                    'apel_hari_besar' => 0,
                ]);
            }

            if ($existingRows->has($dbPegId)) {
                if ($mode === 'update') {
                    $existing = $existingRows->get($dbPegId);
                    \Illuminate\Support\Facades\DB::table('attendance')
                        ->where('id', $existing->id)
                        ->update([
                            'tahun'       => $tahun,
                            'bulan'       => $bulan,
                            'bulan_label' => $encodedMeta,
                            'hadir'       => $hadir,
                            'telat'       => $totalTelatKali,
                            'izin'        => $izinTotal,
                        ]);
                    $updatedCount++;
                }
            } else {
                $newId = \Illuminate\Support\Facades\DB::table('attendance')->insertGetId([
                    'pegawai_id'  => $dbPegId,
                    'tahun'       => $tahun,
                    'bulan'       => $bulan,
                    'bulan_label' => $encodedMeta,
                    'hadir'       => $hadir,
                    'telat'       => $totalTelatKali,
                    'izin'        => $izinTotal,
                    'created_at'  => $now,
                ]);
                $existingRows->put($dbPegId, (object) ['id' => $newId, 'pegawai_id' => $dbPegId]);
                $importedCount++;
            }
        }

        return ['imported' => $importedCount, 'updated' => $updatedCount, 'found' => true];
    }

    /**
     * Impor Data Absensi dari File Excel (.xlsx / .csv).
     * Jika file juga memiliki sheet/tabel PRESTASI, ikut disinkronkan otomatis.
     */
    public function importExcel(Request $request)
    {
        @ini_set('max_execution_time', '0');
        @ini_set('memory_limit', '512M');
        @set_time_limit(0);

        $request->validate([
            'file_excel' => 'required|file|max:10240',
            'bulan'      => 'required|integer|between:1,12',
            'tahun'      => 'required|integer|min:2020|max:2100',
            'mode'       => 'nullable|in:update,skip',
        ]);

        $bulan = (int) $request->input('bulan');
        $tahun = (int) $request->input('tahun');
        $mode = $request->input('mode', 'update');
        $bulanLabel = self::BULAN[$bulan] ?? "Bulan {$bulan}";
        $fullBulanLabel = "{$bulanLabel} {$tahun}";

        $uploadedFile = $request->file('file_excel');
        $rows = $this->readUploadedRows($uploadedFile, 'absensi');
        if (empty($rows)) {
            return back()->with('error', 'Gagal membaca isi file atau file kosong. Pastikan format sesuai template.');
        }

        $resAbsen = $this->importRowsArray($rows, $bulan, $tahun, $mode);
        if (! $resAbsen['found']) {
            // Coba baca seluruh sheet gabungan jika sheet bernama lain
            $allRows = $this->readUploadedRows($uploadedFile, null);
            $resAbsen = $this->importRowsArray($allRows, $bulan, $tahun, $mode);
        }

        if (! $resAbsen['found']) {
            return back()->with('error', 'Header kolom Absensi (NIK, 07.30 - 08.00, dst.) tidak ditemukan dalam file.');
        }

        // Jika di file yang sama juga ada Sheet / Tabel PRESTASI, ikut impor sekalian agar tidak perlu upload 2 kali
        $presNote = '';
        $presRows = $this->readUploadedRows($uploadedFile, 'prestasi');
        if (! empty($presRows)) {
            $resPres = app(PrestasiController::class)->importRowsArray($presRows, $bulan, $tahun, $mode);
            if ($resPres['found'] && ($resPres['imported'] + $resPres['updated']) > 0) {
                $presNote = " (Sekaligus menyinkronkan {$resPres['imported']} data baru & {$resPres['updated']} pembaruan pada SET Prestasi).";
            }
        }

        return redirect()->route('absensi.index', ['bulan' => $bulan, 'tahun' => $tahun])
            ->with('success', "Proses impor selesai! {$resAbsen['imported']} data absensi baru ditambahkan, {$resAbsen['updated']} data diperbarui untuk periode {$fullBulanLabel}." . $presNote);
    }

    protected function validateData(Request $request): array
    {
        return $request->validate([
            'pegawai_id' => 'required|integer',
            'bulan' => 'required|integer|between:1,12',
            'tahun' => 'required|integer|min:2020|max:2100',
            'tgl_rekap_absen' => 'nullable|date',
            'telat_a' => 'required|integer|min:0|max:31',
            'telat_b' => 'required|integer|min:0|max:31',
            'telat_c' => 'required|integer|min:0|max:31',
            'telat_d' => 'required|integer|min:0|max:31',
            'pulang_cepat' => 'required|integer|min:0|max:31',
            'no_in_out' => 'required|integer|min:0|max:31',
            'apel_hari_besar' => 'nullable|integer|min:0|max:31',
        ]);
    }
}
