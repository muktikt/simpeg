<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sinkronisasi awal riwayat_jabatan untuk pegawai lama yang sudah memiliki
     * jabatan di tabel pegawai tetapi belum memiliki baris di riwayat_jabatan.
     */
    public function up(): void
    {
        if (! Schema::hasTable('pegawai') || ! Schema::hasTable('riwayat_jabatan')) {
            return;
        }

        $pegawaiList = DB::table('pegawai')
            ->whereNotNull('jabatan')
            ->where('jabatan', '!=', '')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('riwayat_jabatan')
                    ->whereColumn('riwayat_jabatan.pegawai_id', 'pegawai.id');
            })
            ->select('id', 'nik', 'jabatan', 'unit_kerja', 'created_at')
            ->get();

        $now = now();
        $rows = [];

        foreach ($pegawaiList as $sp) {
            $rawNik = preg_replace('/\s+/', '', trim((string) $sp->nik));
            $tmt = ! empty($sp->created_at) ? substr((string) $sp->created_at, 0, 10) : date('Y-m-d');

            if (strlen($rawNik) >= 4 && ctype_digit(substr($rawNik, 0, 4))) {
                $yy = (int) substr($rawNik, 0, 2);
                $mm = (int) substr($rawNik, 2, 2);
                $year = ($yy > 50) ? (1900 + $yy) : (2000 + $yy);
                if ($mm >= 1 && $mm <= 12 && $year <= (int) date('Y')) {
                    $tmt = sprintf('%04d-%02d-01', $year, $mm);
                }
            }

            $rows[] = [
                'pegawai_id' => $sp->id,
                'jabatan' => $sp->jabatan,
                'unit_kerja' => ! empty($sp->unit_kerja) ? $sp->unit_kerja : '-',
                'tmt' => $tmt,
                'no_sk' => '-',
                'created_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('riwayat_jabatan')->insert($chunk);
        }
    }

    public function down(): void
    {
        // Sengaja dikosongkan agar rollback tidak menghapus riwayat jabatan yang sudah diedit user.
    }
};
