<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ApiPegawaiController;

/*
|--------------------------------------------------------------------------
| API Routes untuk SIMPEG Mobile (Flutter Integration)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {
    // 1. Auth API Publik & Asset Serving (dilindungi Rate Limiter / Throttling)
    Route::post('/login', [ApiPegawaiController::class, 'login'])->middleware('throttle:5,1');
    Route::match(['get', 'options'], '/storage/{path}', [ApiPegawaiController::class, 'serveStorageFile'])->where('path', '.*');
    Route::match(['get', 'options'], '/api/v1/storage/{path}', [ApiPegawaiController::class, 'serveStorageFile'])->where('path', '.*');

    // 2. Seluruh Endpoint Operasional Wajib Terautentikasi Token Pegawai
    Route::middleware('api.key')->group(function () {
        // Ganti Password (Wajib Terautentikasi)
        Route::post('/ganti-password', [ApiPegawaiController::class, 'gantiPassword']);

        // Data Pegawai & Profil
        Route::get('/profile', [ApiPegawaiController::class, 'profile']);
        Route::get('/pegawai', [ApiPegawaiController::class, 'listPegawai']);

        // Keuangan & Payroll
        Route::get('/payroll/slip-gaji', [ApiPegawaiController::class, 'slipGaji']);
        Route::get('/payroll/thr', [ApiPegawaiController::class, 'slipThr']);
        Route::get('/payroll/gaji-13', [ApiPegawaiController::class, 'slipGaji13']);
        Route::get('/payroll/tunjangan-pendidikan', [ApiPegawaiController::class, 'tunjanganPendidikan']);
        Route::get('/payroll/insentif', [ApiPegawaiController::class, 'insentif']);

        // Absensi Kehadiran
        Route::get('/absensi', [ApiPegawaiController::class, 'absensi']);
        Route::post('/absensi/checkin', [ApiPegawaiController::class, 'checkinAbsensi']);
        Route::post('/absensi/checkout', [ApiPegawaiController::class, 'checkoutAbsensi']);

        // Sanksi & Prestasi
        Route::get('/sanksi', [ApiPegawaiController::class, 'sanksi']);
        Route::get('/prestasi', [ApiPegawaiController::class, 'prestasi']);
        Route::get('/sk-sanksi', [ApiPegawaiController::class, 'getSkSanksi']);
        Route::post('/sk-sanksi', [ApiPegawaiController::class, 'storeSkSanksi']);

        // Pengajuan Cuti & Lembur
        Route::get('/cuti', [ApiPegawaiController::class, 'getCuti']);
        Route::get('/cuti/{id}/surat', [ApiPegawaiController::class, 'getCutiSurat'])->where('id', '[0-9]+|p-[0-9]+');
        Route::post('/cuti', [ApiPegawaiController::class, 'storeCuti']);
        Route::match(['put', 'post'], '/cuti/{id}/status', [ApiPegawaiController::class, 'updateCutiStatus'])->whereNumber('id');
        Route::get('/lembur', [ApiPegawaiController::class, 'getLembur']);
        Route::get('/payroll/lembur', [ApiPegawaiController::class, 'getLembur']);
        Route::post('/lembur', [ApiPegawaiController::class, 'storeLembur']);

        // Pengaduan Pegawai
        Route::get('/pengaduan', [ApiPegawaiController::class, 'pengaduan']);
        Route::get('/pengaduan/{id}', [ApiPegawaiController::class, 'showPengaduan'])->whereNumber('id');
        Route::post('/pengaduan', [ApiPegawaiController::class, 'storePengaduan']);
        Route::post('/pengaduan/{id}/status', [ApiPegawaiController::class, 'updateStatusPengaduan']);

        // Dokumen Resmi Kepegawaian (SK & Diklat dari SDM)
        Route::get('/dokumen', [ApiPegawaiController::class, 'dokumenResmi']);
        Route::post('/dokumen', [ApiPegawaiController::class, 'storeDokumen']);
        Route::delete('/dokumen/{id}', [ApiPegawaiController::class, 'deleteDokumen'])->whereNumber('id');
        Route::get('/dokumen/{id}/download', [ApiPegawaiController::class, 'downloadDokumen']);

        // Pengumuman Perusahaan
        Route::get('/pengumuman', [ApiPegawaiController::class, 'pengumuman']);
        Route::post('/pengumuman', [ApiPegawaiController::class, 'storePengumuman']);
        Route::put('/pengumuman/{id}', [ApiPegawaiController::class, 'updatePengumuman'])->whereNumber('id');
        Route::patch('/pengumuman/{id}/status', [ApiPegawaiController::class, 'togglePengumumanStatus'])->whereNumber('id');
        Route::delete('/pengumuman/{id}', [ApiPegawaiController::class, 'deletePengumuman'])->whereNumber('id');
        Route::post('/pengumuman/{id}/baca', [ApiPegawaiController::class, 'markPengumumanRead']);

        // Agenda Kantor
        Route::get('/agenda', [ApiPegawaiController::class, 'getAgenda']);
        Route::post('/agenda', [ApiPegawaiController::class, 'storeAgenda']);
        Route::delete('/agenda/{id}', [ApiPegawaiController::class, 'deleteAgenda'])->whereNumber('id');

        // Tugas Saya (Task Eksekutor Pengaduan)
        Route::get('/tasks', [ApiPegawaiController::class, 'getTasks']);
        Route::post('/tasks/{id}/status', [ApiPegawaiController::class, 'updateTaskStatusApi'])->whereNumber('id');

        // Pusat Notifikasi In-App Mobile (PostgreSQL `notifikasi`)
        Route::get('/notifikasi', [ApiPegawaiController::class, 'getNotifikasi']);
        Route::post('/notifikasi/{id}/read', [ApiPegawaiController::class, 'markNotifikasiRead'])->whereNumber('id');
        Route::post('/notifikasi/read-all', [ApiPegawaiController::class, 'markAllNotifikasiRead']);
    });
});
