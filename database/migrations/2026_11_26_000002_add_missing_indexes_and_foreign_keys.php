<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE INDEX IF NOT EXISTS idx_pengajuan_cuti_pegawai_id ON pengajuan_cuti (pegawai_id)');

        $fks = [
            ['pengajuan_cuti', 'fk_pengajuan_cuti_pegawai', 'pegawai_id', 'pegawai', 'id', 'CASCADE'],
            ['absensi_harian', 'fk_absensi_harian_pegawai', 'pegawai_id', 'pegawai', 'id', 'CASCADE'],
            ['dokumen_pegawai', 'fk_dokumen_pegawai_pegawai', 'pegawai_id', 'pegawai', 'id', 'CASCADE'],
            ['pengumuman_dibaca', 'fk_pengumuman_dibaca_pegawai', 'pegawai_id', 'pegawai', 'id', 'CASCADE'],
            ['riwayat_investigasi_pengaduan', 'fk_riwayat_inv_pengaduan', 'pengaduan_id', 'pengaduan_pegawai', 'id', 'CASCADE'],
        ];

        foreach ($fks as [$table, $constraint, $column, $refTable, $refCol, $onDelete]) {
            if (! Schema::hasTable($table) || ! Schema::hasTable($refTable)) {
                continue;
            }
            $exists = DB::selectOne(
                'SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema = current_schema() AND table_name = ? AND constraint_name = ?',
                [$table, $constraint]
            );
            if ($exists) {
                continue;
            }
            DB::statement(
                "ALTER TABLE \"{$table}\" ADD CONSTRAINT \"{$constraint}\" FOREIGN KEY (\"{$column}\") REFERENCES \"{$refTable}\"(\"{$refCol}\") ON DELETE {$onDelete}"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $drops = [
            ['pengajuan_cuti', 'fk_pengajuan_cuti_pegawai'],
            ['absensi_harian', 'fk_absensi_harian_pegawai'],
            ['dokumen_pegawai', 'fk_dokumen_pegawai_pegawai'],
            ['pengumuman_dibaca', 'fk_pengumuman_dibaca_pegawai'],
            ['riwayat_investigasi_pengaduan', 'fk_riwayat_inv_pengaduan'],
        ];

        foreach ($drops as [$table, $constraint]) {
            if (Schema::hasTable($table)) {
                DB::statement("ALTER TABLE \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$constraint}\"");
            }
        }

        DB::statement('DROP INDEX IF EXISTS idx_pengajuan_cuti_pegawai_id');
    }
};
