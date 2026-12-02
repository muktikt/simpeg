<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PlaceholderController;
use App\Http\Controllers\PegawaiController;
use App\Http\Controllers\PegawaiDetailController;
use App\Http\Controllers\AbsensiController;
use App\Http\Controllers\GajiPokokController;
use App\Http\Controllers\DrdTukinController;
use App\Http\Controllers\SanksiController;
use App\Http\Controllers\PrestasiController;
use App\Http\Controllers\GajiProsesController;
use App\Http\Controllers\ThrController;
use App\Http\Controllers\GajiTigabelasController;
use App\Http\Controllers\InsentifController;
use App\Http\Controllers\PerubahanNikController;
use App\Http\Controllers\CutiController;
use App\Http\Controllers\UserAksesController;
use App\Http\Controllers\DapenmaController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\GajiLaporanController;
use App\Http\Controllers\PotonganKeuController;
use App\Http\Controllers\RekeningBjbController;
use App\Http\Controllers\CekNikController;
use App\Http\Controllers\LaporanPotonganController;
use App\Http\Controllers\SettingAplikasiController;
use App\Http\Controllers\PengaduanController;
use App\Http\Controllers\PengumumanController;
use App\Http\Controllers\DokumenSuratController;
use App\Http\Controllers\TunjanganPendidikanController;
use App\Http\Controllers\InsentifPendidikanController;
use App\Http\Controllers\PejabatTtdController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\NotifikasiController;

Route::get('/', [LoginController::class, 'showLoginForm'])->name('login');
Route::get('/login', [LoginController::class, 'showLoginForm']);
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1')->name('login.attempt');
Route::match(['get', 'post'], '/logout', [LoginController::class, 'logout'])->name('logout');

// Public Storage Assets dengan header CORS lengkap untuk Flutter Web / Mobile
Route::match(['get', 'options'], '/storage/{path}', [\App\Http\Controllers\Api\ApiPegawaiController::class, 'serveStorageFile'])->where('path', '.*');
Route::match(['get', 'options'], '/api/v1/storage/{path}', [\App\Http\Controllers\Api\ApiPegawaiController::class, 'serveStorageFile'])->where('path', '.*');

Route::middleware(['simpeg.auth'])->group(function () {
    Route::get('/beranda', [DashboardController::class, 'index'])->middleware(['simpeg.auth:1,2,7,kspi,kadiv'])->name('dashboard');
    Route::get('/dashboard', fn () => redirect()->route('dashboard'));
    Route::match(['put', 'post'], '/ganti-password', [ProfileController::class, 'updatePassword'])->name('password.update');

    // Data Pegawai - list & laporan perusahaan TIDAK untuk role Pegawai
    // (mereka hanya boleh lihat data diri sendiri lewat halaman Profil).
    // show() tetap terbuka tapi dibatasi di controller: role 5 cuma bisa
    // lihat record miliknya sendiri.
    Route::prefix('pegawai')->name('pegawai.')->group(function () {
        Route::middleware(['simpeg.auth:1,2,7'])->group(function () {
            Route::get('/', [PegawaiController::class, 'index'])->name('index');
            Route::get('/laporan-anak', [PegawaiController::class, 'laporanAnakDiatas21'])->name('laporan-anak');
            Route::get('/per-unit-kerja', [PegawaiController::class, 'perUnitKerja'])->name('per-unit-kerja');
            Route::get('/per-unit-kerja/cetak', [PegawaiController::class, 'cetakPerUnitKerja'])->name('per-unit-kerja.cetak');
        });

        Route::get('/{id}', [PegawaiController::class, 'show'])->whereNumber('id')->name('show');

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/create', [PegawaiController::class, 'create'])->name('create');
            Route::post('/', [PegawaiController::class, 'store'])->name('store');
            Route::get('/{id}/edit', [PegawaiController::class, 'edit'])->whereNumber('id')->name('edit');
            Route::put('/{id}', [PegawaiController::class, 'update'])->whereNumber('id')->name('update');
            Route::delete('/{id}', [PegawaiController::class, 'destroy'])->whereNumber('id')->name('destroy');

            Route::post('/{id}/detail/{type}', [PegawaiDetailController::class, 'store'])->whereNumber('id')->name('detail.store');
            Route::put('/{id}/detail/{type}/{itemId}', [PegawaiDetailController::class, 'update'])->whereNumber('id')->whereNumber('itemId')->name('detail.update');
            Route::delete('/{id}/detail/{type}/{itemId}', [PegawaiDetailController::class, 'destroy'])->whereNumber('id')->whereNumber('itemId')->name('detail.destroy');

            // Angkat Calon Pegawai (CP) jadi Pegawai Tetap (PT) + ganti NIK.
            Route::post('/{id}/angkat-tetap', [PegawaiController::class, 'promoteToTetap'])->whereNumber('id')->name('promote-to-tetap');
        });
    });

    // Absensi - Read & CRUD hanya Admin SDM.
    Route::prefix('absensi')->name('absensi.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [AbsensiController::class, 'index'])->name('index');
        Route::get('/laporan', [AbsensiController::class, 'laporan'])->name('laporan');
        Route::get('/template', [AbsensiController::class, 'downloadTemplate'])->name('template');
        Route::post('/import', [AbsensiController::class, 'importExcel'])->name('import');
        Route::get('/create', [AbsensiController::class, 'create'])->name('create');
        Route::post('/', [AbsensiController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [AbsensiController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [AbsensiController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/destroy-all', [AbsensiController::class, 'destroyAll'])->name('destroy-all');
        Route::delete('/{id}', [AbsensiController::class, 'destroy'])->whereNumber('id')->name('destroy');

        // SET Hari Kerja - satu nilai global, bukan daftar.
        Route::get('/hari-kerja', [AbsensiController::class, 'hariKerjaEdit'])->name('hari-kerja');
        Route::put('/hari-kerja', [AbsensiController::class, 'hariKerjaUpdate'])->name('hari-kerja.update');
    });

    // Gaji Pokok - Admin SDM only
    Route::prefix('gaji-pokok')->name('gaji-pokok.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [GajiPokokController::class, 'index'])->name('index');
        Route::get('/laporan', [GajiPokokController::class, 'laporan'])->name('laporan');
        Route::get('/create', [GajiPokokController::class, 'create'])->name('create');
        Route::post('/', [GajiPokokController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [GajiPokokController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [GajiPokokController::class, 'update'])->whereNumber('id')->name('update');
    });

    // DRD Tukin - Admin SDM only
    Route::prefix('drd-tukin')->name('drd-tukin.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [DrdTukinController::class, 'index'])->name('index');
        Route::get('/create', [DrdTukinController::class, 'create'])->name('create');
        Route::post('/', [DrdTukinController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [DrdTukinController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [DrdTukinController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [DrdTukinController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // Sanksi Pegawai - Laporan & Cetak untuk SDM (Role 1), Keuangan (Role 2), & Direksi (Role 7)
    Route::prefix('sanksi')->name('sanksi.')->group(function () {
        Route::middleware(['simpeg.auth:1,2,7'])->group(function () {
            Route::get('/laporan', [SanksiController::class, 'laporan'])->name('laporan');
            Route::get('/cetak-all', [SanksiController::class, 'cetakAll'])->name('cetak-all');
            Route::get('/cetak-pegawai', [SanksiController::class, 'cetakPegawai'])->name('cetak-pegawai');
        });

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/', [SanksiController::class, 'index'])->name('index');
            Route::get('/create', [SanksiController::class, 'create'])->name('create');
            Route::post('/', [SanksiController::class, 'store'])->name('store');
            Route::get('/{id}/edit', [SanksiController::class, 'edit'])->whereNumber('id')->name('edit');
            Route::put('/{id}', [SanksiController::class, 'update'])->whereNumber('id')->name('update');
            Route::delete('/{id}', [SanksiController::class, 'destroy'])->whereNumber('id')->name('destroy');
        });
    });

    // Prestasi - Admin SDM only
    Route::prefix('prestasi')->name('prestasi.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [PrestasiController::class, 'index'])->name('index');
        Route::get('/laporan', [PrestasiController::class, 'laporan'])->name('laporan');
        Route::get('/template', [PrestasiController::class, 'downloadTemplate'])->name('template');
        Route::post('/import', [PrestasiController::class, 'importExcel'])->name('import');
        Route::get('/create', [PrestasiController::class, 'create'])->name('create');
        Route::post('/', [PrestasiController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [PrestasiController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [PrestasiController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/destroy-all', [PrestasiController::class, 'destroyAll'])->name('destroy-all');
        Route::delete('/{id}', [PrestasiController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // Gaji Proses - Admin SDM (1) dan Direksi (7). Role 5 (Pegawai) untuk detail slip pribadi.
    Route::prefix('gaji-proses')->name('gaji-proses.')->group(function () {
        Route::get('/{id}', [GajiProsesController::class, 'show'])->middleware(['simpeg.auth:1,5,7'])->whereNumber('id')->name('show');

        Route::middleware(['simpeg.auth:1,7'])->group(function () {
            Route::get('/', [GajiProsesController::class, 'index'])->name('index');
            // Route::get('/audit', [GajiProsesController::class, 'audit'])->name('audit'); // Dinonaktifkan sesuai permintaan user
            Route::post('/terbitkan-semua', [GajiProsesController::class, 'terbitkanSemua'])->name('terbitkan-semua');
            Route::post('/{id}/terbitkan', [GajiProsesController::class, 'terbitkan'])->whereNumber('id')->name('terbitkan');
        });

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/create', [GajiProsesController::class, 'create'])->name('create');
            Route::post('/', [GajiProsesController::class, 'store'])->name('store');
            Route::delete('/{id}', [GajiProsesController::class, 'destroy'])->whereNumber('id')->name('destroy');
            Route::get('/ajax/hitung-keluarga/{pegawaiId}', [GajiProsesController::class, 'hitungKeluargaJson'])->whereNumber('pegawaiId')->name('hitung-keluarga');
        });
    });

    // THR - Admin SDM (1) dan Direksi (7). Role 5 (Pegawai) untuk slip pribadi.
    Route::prefix('thr')->name('thr.')->group(function () {
        Route::middleware(['simpeg.auth:1,5,7'])->group(function () {
            Route::get('/laporan/slip', [ThrController::class, 'laporanSlip'])->name('laporan-slip');
            Route::get('/{id}', [ThrController::class, 'show'])->whereNumber('id')->name('show');
        });

        Route::middleware(['simpeg.auth:1,2,7'])->group(function () {
            Route::get('/laporan/buku-besar', [ThrController::class, 'laporanBukuBesar'])->name('laporan-buku-besar');
            Route::get('/laporan/buku-besar-per-sub', [ThrController::class, 'laporanBukuBesarPerSub'])->name('laporan-buku-besar-per-sub');
        });

        Route::middleware(['simpeg.auth:1,7'])->group(function () {
            Route::get('/', [ThrController::class, 'index'])->name('index');
            Route::post('/{id}/terbitkan', [ThrController::class, 'terbitkan'])->whereNumber('id')->name('terbitkan');
        });

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/create', [ThrController::class, 'create'])->name('create');
            Route::post('/', [ThrController::class, 'store'])->name('store');
            Route::delete('/{id}', [ThrController::class, 'destroy'])->whereNumber('id')->name('destroy');
            Route::get('/ajax/hitung-keluarga/{pegawaiId}', [ThrController::class, 'hitungKeluargaJson'])->whereNumber('pegawaiId')->name('hitung-keluarga');
        });
    });

    // Gaji 13 / Tunjangan Pendidikan
    Route::prefix('gaji-tigabelas')->name('gaji-tigabelas.')->group(function () {
        Route::middleware(['simpeg.auth:1,5,7'])->group(function () {
            Route::get('/laporan/slip', [GajiTigabelasController::class, 'laporanSlip'])->name('laporan-slip');
            Route::get('/{id}', [GajiTigabelasController::class, 'show'])->whereNumber('id')->name('show');
        });

        Route::middleware(['simpeg.auth:1,2,7'])->group(function () {
            Route::get('/laporan/buku-besar', [GajiTigabelasController::class, 'laporanBukuBesar'])->name('laporan-buku-besar');
            Route::get('/laporan/buku_besar', fn () => redirect()->route('gaji-tigabelas.laporan-buku-besar'));
            Route::get('/laporan/buku-besar-per-sub', [GajiTigabelasController::class, 'laporanBukuBesarPerSub'])->name('laporan-buku-besar-per-sub');
            Route::get('/laporan/buku_besar_per_sub', fn () => redirect()->route('gaji-tigabelas.laporan-buku-besar-per-sub'));
        });

        Route::middleware(['simpeg.auth:1,7'])->group(function () {
            Route::get('/', [GajiTigabelasController::class, 'index'])->name('index');
            Route::post('/{id}/terbitkan', [GajiTigabelasController::class, 'terbitkan'])->whereNumber('id')->name('terbitkan');
        });

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/create', [GajiTigabelasController::class, 'create'])->name('create');
            Route::post('/', [GajiTigabelasController::class, 'store'])->name('store');
            Route::delete('/{id}', [GajiTigabelasController::class, 'destroy'])->whereNumber('id')->name('destroy');
            Route::get('/ajax/hitung-keluarga/{pegawaiId}', [GajiTigabelasController::class, 'hitungKeluargaJson'])->whereNumber('pegawaiId')->name('hitung-keluarga');
        });
    });

    // Tunjangan Pendidikan (Input & Slip Regulasi 2026 - Format Gambar 1)
    Route::prefix('tunjangan-pendidikan')->name('tunjangan-pendidikan.')->group(function () {
        Route::middleware(['simpeg.auth:1,2,5,7'])->group(function () {
            Route::get('/', [TunjanganPendidikanController::class, 'index'])->name('index');
            Route::get('/slip/{id}', [TunjanganPendidikanController::class, 'show'])->whereNumber('id')->name('show');
            Route::get('/{id}', [TunjanganPendidikanController::class, 'show'])->whereNumber('id');
        });
        Route::middleware(['simpeg.auth:1,2'])->group(function () {
            Route::get('/create', [TunjanganPendidikanController::class, 'create'])->name('create');
            Route::post('/', [TunjanganPendidikanController::class, 'store'])->name('store');
            Route::delete('/{id}', [TunjanganPendidikanController::class, 'destroy'])->whereNumber('id')->name('destroy');
            Route::get('/ajax/hitung-keluarga/{nik}', [TunjanganPendidikanController::class, 'hitungKeluargaJson'])->name('hitung-keluarga');
        });
    });

    // Insentif Pendidikan (Input & Slip Regulasi 2026 - Format Gambar 2)
    Route::prefix('insentif-pendidikan')->name('insentif-pendidikan.')->group(function () {
        Route::middleware(['simpeg.auth:1,2,5,7'])->group(function () {
            Route::get('/', [InsentifPendidikanController::class, 'index'])->name('index');
            Route::get('/slip/{id}', [InsentifPendidikanController::class, 'show'])->whereNumber('id')->name('show');
            Route::get('/{id}', [InsentifPendidikanController::class, 'show'])->whereNumber('id');
        });
        Route::middleware(['simpeg.auth:1,2'])->group(function () {
            Route::get('/create', [InsentifPendidikanController::class, 'create'])->name('create');
            Route::post('/', [InsentifPendidikanController::class, 'store'])->name('store');
            Route::delete('/{id}', [InsentifPendidikanController::class, 'destroy'])->whereNumber('id')->name('destroy');
            Route::get('/ajax/hitung-insentif/{nik}', [InsentifPendidikanController::class, 'hitungInsentifJson'])->name('hitung-insentif');
        });
    });

    // Insentif - Admin SDM (1), Keuangan (2), Direksi (7), Pegawai (5)
    Route::prefix('insentif')->name('insentif.')->group(function () {
        Route::middleware(['simpeg.auth:1,2,5,7'])->group(function () {
            Route::get('/laporan/slip', [InsentifController::class, 'laporanSlip'])->name('laporan-slip');
            Route::get('/slip/{id}', [InsentifController::class, 'show'])->whereNumber('id')->name('show');
            Route::get('/{id}', [InsentifController::class, 'show'])->whereNumber('id');
        });
        Route::middleware(['simpeg.auth:1,2,7'])->group(function () {
            Route::get('/laporan/buku-besar', [InsentifController::class, 'laporanBukuBesar'])->name('laporan-buku-besar');
            Route::get('/laporan/buku-besar-per-sub', [InsentifController::class, 'laporanBukuBesarPerSub'])->name('laporan-buku-besar-per-sub');
        });
    });

    // SET Aplikasi - Admin only
    Route::prefix('setting-aplikasi')->name('setting-aplikasi.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [SettingAplikasiController::class, 'index'])->name('index');
        Route::put('/', [SettingAplikasiController::class, 'update'])->name('update');
    });

    // SET Pejabat Penandatangan Laporan Dinamis (tbl_ttd) - Dinonaktifkan sesuai permintaan user
    // Route::prefix('pejabat-ttd')->name('pejabat-ttd.')->middleware(['simpeg.auth:1,2,7'])->group(function () {
    //     Route::get('/', [PejabatTtdController::class, 'index'])->name('index');
    //     Route::get('/{id}/edit', [PejabatTtdController::class, 'edit'])->whereNumber('id')->name('edit');
    //     Route::post('/{id}', [PejabatTtdController::class, 'update'])->whereNumber('id')->name('update');
    // });

    // Dokumen Surat Pegawai (Unggah & Kelola untuk Admin SDM, Unduh untuk semua user)
    Route::prefix('dokumen-surat')->name('dokumen-surat.')->group(function () {
        Route::get('/download/{id?}', [DokumenSuratController::class, 'download'])->middleware(['simpeg.auth'])->name('download');
        Route::get('/cetak/{id?}', [DokumenSuratController::class, 'cetak'])->middleware(['simpeg.auth'])->name('cetak');

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/', [DokumenSuratController::class, 'index'])->name('index');
            Route::post('/upload', [DokumenSuratController::class, 'store'])->name('store');
            Route::delete('/{pegawaiId}/{jenis}', [DokumenSuratController::class, 'destroy'])->name('destroy');
        });
    });

    // Perubahan NIK - Admin only.
    Route::prefix('perubahan-nik')->name('perubahan-nik.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [PerubahanNikController::class, 'index'])->name('index');
        Route::post('/', [PerubahanNikController::class, 'update'])->name('update');
    });

    // Cuti Pegawai & Laporan Cuti
    Route::prefix('cuti')->name('cuti.')->group(function () {
        Route::get('/', [CutiController::class, 'index'])->middleware(['simpeg.auth:1,5,7'])->name('index');
        Route::post('/', [CutiController::class, 'store'])->middleware(['simpeg.auth:1,5'])->name('store');
        Route::get('/{id}/surat', [CutiController::class, 'surat'])->middleware(['simpeg.auth:1,5,7'])->name('surat');
        Route::put('/{id}/status', [CutiController::class, 'updateStatus'])->middleware(['simpeg.auth:1'])->whereNumber('id')->name('update-status');
    });

    // Kelola Pengumuman (SDM CRUD & Sinkronisasi Mobile)
    Route::prefix('pengumuman')->name('pengumuman.')->group(function () {
        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/', [PengumumanController::class, 'index'])->name('index');
            Route::get('/create', [PengumumanController::class, 'create'])->name('create');
            Route::post('/', [PengumumanController::class, 'store'])->name('store');
            Route::get('/{id}/edit', [PengumumanController::class, 'edit'])->whereNumber('id')->name('edit');
            Route::put('/{id}', [PengumumanController::class, 'update'])->whereNumber('id')->name('update');
            Route::delete('/{id}', [PengumumanController::class, 'destroy'])->whereNumber('id')->name('destroy');
            Route::post('/{id}/toggle-aktif', [PengumumanController::class, 'toggleAktif'])->whereNumber('id')->name('toggle-aktif');
            Route::post('/{id}/toggle-sematkan', [PengumumanController::class, 'toggleSematkan'])->whereNumber('id')->name('toggle-sematkan');
        });
        Route::get('/{id}', [PengumumanController::class, 'show'])->middleware(['simpeg.auth:1,2,5,7'])->whereNumber('id')->name('show');
    });

    // Pengaturan Akun Pengguna (Hak Akses User) - Admin only.
    Route::prefix('user-akses')->name('user-akses.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [UserAksesController::class, 'index'])->name('index');
        Route::get('/create', [UserAksesController::class, 'create'])->name('create');
        Route::post('/', [UserAksesController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [UserAksesController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [UserAksesController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [UserAksesController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // Audit Trail & Log Aktivitas Pengguna - Dinonaktifkan sesuai permintaan user
    // Route::prefix('audit-log')->name('audit-log.')->middleware(['simpeg.auth:1,7'])->group(function () {
    //     Route::get('/', [AuditLogController::class, 'index'])->name('index');
    //     Route::get('/cetak', [AuditLogController::class, 'cetak'])->name('cetak');
    // });

    // Pusat Notifikasi In-App & Status Tracking (Semua Role: 1, 2, 5, 7)
    Route::prefix('notifikasi')->name('notifikasi.')->middleware(['simpeg.auth:1,2,5,7'])->group(function () {
        Route::get('/', [NotifikasiController::class, 'index'])->name('index');
        Route::get('/count', [NotifikasiController::class, 'unreadCount'])->name('count');
        Route::post('/{id}/read', [NotifikasiController::class, 'markAsRead'])->whereNumber('id')->name('read');
        Route::post('/read-all', [NotifikasiController::class, 'markAllAsRead'])->name('read-all');
    });

    // Asuransi (Dapenma) - Admin SDM only
    Route::prefix('dapenma')->name('dapenma.')->middleware(['simpeg.auth:1'])->group(function () {
        Route::get('/', [DapenmaController::class, 'index'])->name('index');
        Route::get('/create', [DapenmaController::class, 'create'])->name('create');
        Route::post('/', [DapenmaController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [DapenmaController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [DapenmaController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [DapenmaController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // Laporan Penggajian - Direksi di sistem lama HANYA punya akses ke
    // Laporan Penggajian
    Route::prefix('gaji-laporan')->name('gaji-laporan.')->group(function () {
        Route::middleware(['simpeg.auth:1,5,7'])->group(function () {
            Route::get('/slip-gaji', [GajiLaporanController::class, 'slipGaji'])->name('slip-gaji');
        });

        Route::middleware(['simpeg.auth:1,2,7'])->group(function () {
            Route::get('/buku-besar', [GajiLaporanController::class, 'bukuBesar'])->name('buku-besar');
            Route::get('/buku-besar-per-sub', [GajiLaporanController::class, 'bukuBesarPerSub'])->name('buku-besar-per-sub');
        });

        Route::middleware(['simpeg.auth:1,5'])->group(function () {
            Route::get('/lembur', [GajiLaporanController::class, 'lembur'])->name('lembur');
        });
        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/lembur/template', [GajiLaporanController::class, 'downloadTemplateLembur'])->name('lembur.template');
            Route::post('/lembur/import', [GajiLaporanController::class, 'importExcelLembur'])->name('lembur.import');
        });

        Route::middleware(['simpeg.auth:1,2'])->group(function () {
            Route::get('/payroll', [GajiLaporanController::class, 'payroll'])->name('payroll');
            Route::get('/pajak', [GajiLaporanController::class, 'pajak'])->name('pajak');
        });

        Route::middleware(['simpeg.auth:1'])->group(function () {
            Route::get('/bpjstk', [GajiLaporanController::class, 'bpjstk'])->name('bpjstk');
            Route::get('/tunj-perumahan', [GajiLaporanController::class, 'tunjPerumahan'])->name('tunj-perumahan');
        });
    });

    // ══════════════════════════════════════════════════════════════
    // MODUL KEUANGAN — Potongan, Rekening BJB, Cek NIK, Laporan
    // Hak akses: Role 2 (Keuangan) — sesuai menu_incl_keu.php lama
    // ══════════════════════════════════════════════════════════════

    // Potongan Keuangan (Gaji / THR / Gaji 13) - CRUD + terbitkan + belum-masuk + Import Excel + Realtime Status
    Route::prefix('potongan-keu')->name('potongan-keu.')->middleware(['simpeg.auth:1,2'])->group(function () {
        Route::get('/{tipe}', [PotonganKeuController::class, 'index'])->name('index')->where('tipe', 'gaji|thr|gaji13');
        Route::get('/{tipe}/terbit', [PotonganKeuController::class, 'terbitIndex'])->name('terbit')->where('tipe', 'gaji|thr|gaji13');
        Route::get('/{tipe}/create', [PotonganKeuController::class, 'create'])->name('create')->where('tipe', 'gaji|thr|gaji13');
        Route::post('/{tipe}', [PotonganKeuController::class, 'store'])->name('store')->where('tipe', 'gaji|thr|gaji13');
        Route::get('/{tipe}/template', [PotonganKeuController::class, 'downloadTemplate'])->name('template')->where('tipe', 'gaji|thr|gaji13');
        Route::post('/{tipe}/import', [PotonganKeuController::class, 'importExcel'])->name('import')->where('tipe', 'gaji|thr|gaji13');
        Route::get('/{tipe}/realtime-status', [PotonganKeuController::class, 'realtimeStatus'])->name('realtime-status')->where('tipe', 'gaji|thr|gaji13');
        Route::post('/{tipe}/setujui-kepegawaian', [PotonganKeuController::class, 'setujuiKepegawaian'])->name('setujui-kepegawaian')->where('tipe', 'gaji|thr|gaji13');
        Route::get('/{tipe}/{id}/edit', [PotonganKeuController::class, 'edit'])->name('edit')->where('tipe', 'gaji|thr|gaji13')->whereNumber('id');
        Route::put('/{tipe}/{id}', [PotonganKeuController::class, 'update'])->name('update')->where('tipe', 'gaji|thr|gaji13')->whereNumber('id');
        Route::delete('/{tipe}/{id}', [PotonganKeuController::class, 'destroy'])->name('destroy')->where('tipe', 'gaji|thr|gaji13')->whereNumber('id');
        Route::post('/{tipe}/terbitkan', [PotonganKeuController::class, 'terbitkan'])->name('terbitkan')->where('tipe', 'gaji|thr|gaji13');
        Route::post('/{tipe}/batal-terbit', [PotonganKeuController::class, 'batalTerbit'])->name('batal-terbit')->where('tipe', 'gaji|thr|gaji13');
        Route::post('/{tipe}/salin-bulan-lalu', [PotonganKeuController::class, 'salinBulanLalu'])->name('salin-bulan-lalu')->where('tipe', 'gaji|thr|gaji13');
        Route::get('/{tipe}/belum-masuk', [PotonganKeuController::class, 'belumMasuk'])->name('belum-masuk')->where('tipe', 'gaji|thr|gaji13');
    });

    // Rekening BJB - CRUD
    Route::prefix('rekening-bjb')->name('rekening-bjb.')->middleware(['simpeg.auth:2'])->group(function () {
        Route::get('/', [RekeningBjbController::class, 'index'])->name('index');
        Route::get('/create', [RekeningBjbController::class, 'create'])->name('create');
        Route::post('/', [RekeningBjbController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [RekeningBjbController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [RekeningBjbController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [RekeningBjbController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::get('/belum-masuk', [RekeningBjbController::class, 'belumMasuk'])->name('belum-masuk');
    });

    // Cek NIK, Komparasi Selisih & Hapus Kesalahan NIK
    Route::prefix('cek-nik')->name('cek-nik.')->middleware(['simpeg.auth:1,2'])->group(function () {
        Route::get('/komparasi', [CekNikController::class, 'komparasi'])->name('komparasi');
        Route::get('/bulan-lalu', [CekNikController::class, 'bulanLalu'])->name('bulan-lalu');
        Route::get('/bulan-ini', [CekNikController::class, 'bulanIni'])->name('bulan-ini');
        Route::get('/hapus', [CekNikController::class, 'hapusForm'])->name('hapus');
        Route::post('/hapus', [CekNikController::class, 'hapusProses'])->name('hapus.proses');
    });

    // Laporan Potongan Keuangan
    Route::prefix('laporan-potongan')->name('laporan-potongan.')->middleware(['simpeg.auth:1,2,7'])->group(function () {
        Route::get('/potongan-keu', [LaporanPotonganController::class, 'potonganKeu'])->name('potongan-keu');
        Route::get('/potongan-keu-minus', [LaporanPotonganController::class, 'potonganKeuMinus'])->name('potongan-keu-minus');
        Route::get('/potongan-keu-minus/cetak', [LaporanPotonganController::class, 'cetakMinus'])->name('cetak-minus');
        Route::get('/potongan-keu-minus/cetak-payroll', [LaporanPotonganController::class, 'cetakPayrollMinus'])->name('cetak-payroll-minus');
        Route::get('/potongan-keu-non-minus', [LaporanPotonganController::class, 'potonganKeuNonMinus'])->name('potongan-keu-non-minus');
        Route::get('/potongan-keu-non-minus/cetak', [LaporanPotonganController::class, 'cetakNonMinus'])->name('cetak-non-minus');
        Route::get('/potongan-bpjs', [LaporanPotonganController::class, 'potonganBpjs'])->name('potongan-bpjs');
        Route::get('/potongan-thr', [LaporanPotonganController::class, 'potonganThr'])->name('potongan-thr');
        Route::get('/payroll-thr', [LaporanPotonganController::class, 'payrollThr'])->name('payroll-thr');
        Route::get('/pajak-thr', [LaporanPotonganController::class, 'pajakThr'])->name('pajak-thr');
        Route::get('/payroll-gaji13', [LaporanPotonganController::class, 'payrollGaji13'])->name('payroll-gaji13');
        Route::get('/pajak-gaji13', [LaporanPotonganController::class, 'pajakGaji13'])->name('pajak-gaji13');
    });

    // ══════════════════════════════════════════════════════════════

    // Approval - dashboard kotak masuk & aksi approval terpadu (single / bulk)
    Route::get('/approval', [ApprovalController::class, 'index'])->middleware(['simpeg.auth:1,2,7'])->name('approval.index');
    Route::post('/approval/approve', [ApprovalController::class, 'approveSingle'])->middleware(['simpeg.auth:1,2,7'])->name('approval.approve');
    Route::post('/approval/approve-bulk', [ApprovalController::class, 'approveBulk'])->middleware(['simpeg.auth:1,2,7'])->name('approval.approve-bulk');

    // Pengaduan Pegawai - Multi-Role Workflow (Pegawai, Kadiv, KSPI, DIRUT, TPDPK, SDM)
    Route::prefix('pengaduan')->name('pengaduan.')->group(function () {
        Route::get('/', [PengaduanController::class, 'index'])->name('index');
        Route::post('/', [PengaduanController::class, 'store'])->name('store');
        Route::get('/{id}', [PengaduanController::class, 'detail'])->whereNumber('id')->name('detail');
        Route::get('/{id}/surat', [PengaduanController::class, 'surat'])->whereNumber('id')->name('surat');

        // Aksi Role Kadiv
        Route::post('/{id}/kadiv-verifikasi', [PengaduanController::class, 'kadivVerifikasi'])->whereNumber('id')->name('kadiv-verifikasi');
        Route::post('/{id}/kadiv-alihkan', [PengaduanController::class, 'kadivAlihkan'])->whereNumber('id')->name('kadiv-alihkan');

        // Aksi Role KSPI
        Route::post('/{id}/kspi-tolak', [PengaduanController::class, 'kspiTolak'])->whereNumber('id')->name('kspi-tolak');
        Route::post('/{id}/kspi-teruskan-dirut', [PengaduanController::class, 'kspiTeruskanDirut'])->whereNumber('id')->name('kspi-teruskan-dirut');
        Route::post('/{id}/kspi-pilih-eksekutor', [PengaduanController::class, 'kspiPilihEksekutor'])->whereNumber('id')->name('kspi-pilih-eksekutor');
        Route::post('/{id}/kspi-review-hasil', [PengaduanController::class, 'kspiReviewHasil'])->whereNumber('id')->name('kspi-review-hasil');

        // Aksi Role DIRUT
        Route::post('/{id}/dirut-tahap1', [PengaduanController::class, 'dirutTahap1'])->whereNumber('id')->name('dirut-tahap1');
        Route::post('/{id}/dirut-tahap2', [PengaduanController::class, 'dirutTahap2'])->whereNumber('id')->name('dirut-tahap2');
        Route::post('/{id}/dirut-peninjauan-kembali', [PengaduanController::class, 'dirutPeninjauanKembali'])->whereNumber('id')->name('dirut-peninjauan-kembali');

        // Aksi Role TPDPK / Kadiv (Eksekutor Investigasi)
        Route::post('/{id}/tpdpk-hasil-investigasi', [PengaduanController::class, 'tpdpkHasilInvestigasi'])->whereNumber('id')->name('tpdpk-hasil-investigasi');

        // Aksi Role SDM (Penerbitan Surat Putusan Sanksi)
        Route::post('/{id}/sdm-putusan-sanksi', [PengaduanController::class, 'sdmPutusanSanksi'])->whereNumber('id')->name('sdm-putusan-sanksi');

        // Aksi Eksekutor Tasks
        Route::post('/tasks/{taskId}/update', [PengaduanController::class, 'updateTask'])->whereNumber('taskId')->name('task-update');
    });

    // Profile - Khusus role Pegawai (role 5) di web. Admin & Keuangan mengelola data via Data Pegawai.
    Route::prefix('profile')->name('profile.')->middleware(['simpeg.auth:5'])->group(function () {
        Route::get('/', [ProfileController::class, 'show'])->name('show');
        Route::put('/password', [ProfileController::class, 'updatePassword'])->name('update-password');
        Route::post('/dokumen', [ProfileController::class, 'uploadDokumen'])->name('upload-dokumen');
        Route::post('/keluarga', [ProfileController::class, 'storeKeluarga'])->name('keluarga.store');
        Route::delete('/keluarga/{id}', [ProfileController::class, 'destroyKeluarga'])->whereNumber('id')->name('keluarga.destroy');
        
        // Curriculum Vitae (CV) - diisi mandiri oleh pegawai yang login.
        Route::put('/cv/biodata', [ProfileController::class, 'updateBiodata'])->name('cv.biodata');
        Route::put('/cv/kompetensi', [ProfileController::class, 'updateKompetensi'])->name('cv.kompetensi');
        Route::post('/cv/detail/{type}', [ProfileController::class, 'storeCvDetail'])->name('cv.detail.store');
        Route::put('/cv/detail/{type}/{itemId}', [ProfileController::class, 'updateCvDetail'])->whereNumber('itemId')->name('cv.detail.update');
        Route::delete('/cv/detail/{type}/{itemId}', [ProfileController::class, 'destroyCvDetail'])->whereNumber('itemId')->name('cv.detail.destroy');
        Route::get('/cv/cetak', [ProfileController::class, 'cvCetak'])->name('cv.cetak');
        
        // Download berkas fisik Surat Kerja / Surat Diklat milik pegawai yang login.
        Route::get('/dokumen/{jenis}/download', [ProfileController::class, 'downloadDokumen'])
            ->where('jenis', 'sk|diklat')
            ->name('dokumen.download');
    });

    // Semua modul lama yang belum dimigrasikan -> halaman placeholder.
    Route::get('/modul/{slug}', [PlaceholderController::class, 'show'])->name('placeholder');
});
