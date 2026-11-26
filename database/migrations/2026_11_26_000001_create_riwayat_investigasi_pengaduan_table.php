<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('riwayat_investigasi_pengaduan')) {
            Schema::create('riwayat_investigasi_pengaduan', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('pengaduan_id')->index();
                $table->integer('tahap_ke')->default(1);
                $table->string('jenis_tahap', 60)->default('investigasi_awal');
                $table->string('eksekutor', 40)->nullable();
                $table->string('eksekutor_divisi_kadiv', 40)->nullable();
                $table->text('petugas_investigasi')->nullable();
                $table->string('oleh', 150)->nullable();
                $table->string('role', 50)->nullable();
                $table->string('kesimpulan_investigasi', 40)->nullable();
                $table->text('hasil_investigasi')->nullable();
                $table->text('surat_rekomendasi')->nullable();
                $table->text('catatan_peninjauan_kembali')->nullable();
                $table->text('investigasi_foto')->nullable();
                $table->text('investigasi_dokumen')->nullable();
                $table->text('investigasi_video')->nullable();
                $table->text('investigasi_voice')->nullable();
                $table->timestamp('tanggal')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('riwayat_investigasi_pengaduan');
    }
};
