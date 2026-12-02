<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ApiPegawaiController;
use App\Services\OneSignalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushNotificationAuditTest extends TestCase
{
    private object $pelapor;
    private object $kasir;
    private object $kadivTeknik;
    private object $kadivAdmin;
    private object $kspi;
    private object $dirut;
    private object $sdm;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.onesignal.app_id' => 'be392c07-5e8e-4f89-9129-e1cbf6503bea',
            'services.onesignal.rest_api_key' => 'os_v2_app_testkey123',
        ]);

        Schema::dropIfExists('riwayat_status_pengaduan');
        Schema::dropIfExists('pengaduan_pegawai');
        Schema::dropIfExists('notifikasi');
        Schema::dropIfExists('pegawai');

        Schema::create('pegawai', function ($table) {
            $table->string('id')->primary();
            $table->string('nik')->unique();
            $table->string('name');
            $table->string('unit_kerja')->nullable();
            $table->string('golongan')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('role')->default('pegawai');
            $table->string('userlevel')->default('5');
            $table->string('divisi_kadiv')->nullable();
        });

        Schema::create('notifikasi', function ($table) {
            $table->increments('id');
            $table->string('untuk_pegawai_id');
            $table->string('judul');
            $table->text('pesan');
            $table->boolean('dibaca')->default(false);
            $table->timestamp('waktu')->nullable();
            $table->integer('pengaduan_id')->nullable();
            $table->integer('pengumuman_id')->nullable();
            $table->integer('task_id')->nullable();
            $table->timestamps();
        });

        Schema::create('pengaduan_pegawai', function ($table) {
            $table->increments('id');
            $table->string('nomor_pengaduan')->nullable();
            $table->string('pelapor_id')->nullable();
            $table->string('nik')->nullable();
            $table->string('nama_pegawai')->nullable();
            $table->string('cabang')->nullable();
            $table->string('golongan')->nullable();
            $table->string('kategori')->nullable();
            $table->string('judul')->nullable();
            $table->text('deskripsi')->nullable();
            $table->string('pihak_terlapor')->nullable();
            $table->string('nik_pelaku')->nullable();
            $table->string('jabatan_pelaku')->nullable();
            $table->boolean('anonim')->default(false);
            $table->text('foto_bukti')->nullable();
            $table->text('dokumen_pendukung')->nullable();
            $table->text('video_bukti')->nullable();
            $table->text('voice_note')->nullable();
            $table->string('status')->default('menungguKadiv');
            $table->timestamp('tanggal_pengaduan')->nullable();
            $table->timestamps();
        });

        Schema::create('riwayat_status_pengaduan', function ($table) {
            $table->increments('id');
            $table->integer('pengaduan_id');
            $table->string('status')->nullable();
            $table->string('status_lama')->nullable();
            $table->string('oleh')->nullable();
            $table->string('role')->nullable();
            $table->string('aksi')->nullable();
            $table->text('keterangan')->nullable();
            $table->timestamp('tanggal')->nullable();
            $table->timestamps();
        });

        DB::table('pegawai')->insert([
            ['id' => 'u-peg', 'nik' => '1711001', 'name' => 'Pegawai Satu', 'role' => 'pegawai', 'userlevel' => '5', 'divisi_kadiv' => null],
            ['id' => 'u-kasir', 'nik' => '1711002', 'name' => 'Kasir Satu', 'role' => 'kasir', 'userlevel' => '5', 'divisi_kadiv' => null],
            ['id' => 'u-kdv-tek', 'nik' => '1711251', 'name' => 'Nurkhuliyah', 'role' => 'kadivKategori', 'userlevel' => '5', 'divisi_kadiv' => 'teknik'],
            ['id' => 'u-kdv-adm', 'nik' => '1711571', 'name' => 'Ghani Rashid', 'role' => 'kadivKategori', 'userlevel' => '5', 'divisi_kadiv' => 'administrasi'],
            ['id' => 'u-kspi', 'nik' => '1711161', 'name' => 'Dodi Sudrajat', 'role' => 'kspi', 'userlevel' => '5', 'divisi_kadiv' => null],
            ['id' => 'u-dirut', 'nik' => '1700001', 'name' => 'Nurpan', 'role' => 'direktur', 'userlevel' => '7', 'divisi_kadiv' => null],
            ['id' => 'u-sdm', 'nik' => '1711254', 'name' => 'Heddy Kelana', 'role' => 'sdm', 'userlevel' => '1', 'divisi_kadiv' => null],
        ]);

        $this->pelapor = DB::table('pegawai')->where('id', 'u-peg')->first();
        $this->kasir = DB::table('pegawai')->where('id', 'u-kasir')->first();
        $this->kadivTeknik = DB::table('pegawai')->where('id', 'u-kdv-tek')->first();
        $this->kadivAdmin = DB::table('pegawai')->where('id', 'u-kdv-adm')->first();
        $this->kspi = DB::table('pegawai')->where('id', 'u-kspi')->first();
        $this->dirut = DB::table('pegawai')->where('id', 'u-dirut')->first();
        $this->sdm = DB::table('pegawai')->where('id', 'u-sdm')->first();
    }

    public function test_onesignal_uses_v2_key_header_and_expands_kasir_and_kadiv_roles(): void
    {
        Http::fake([
            'https://api.onesignal.com/notifications' => Http::response(['id' => 'os-1'], 200),
        ]);

        $ok = OneSignalService::kirimPengumuman(
            'Info Penting',
            'Jadwal apel pagi besok.',
            ['pegawai', 'kadiv'],
            ['pengumuman_id' => 99]
        );

        $this->assertTrue($ok);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.onesignal.com/notifications'
                && $request->hasHeader('Authorization', 'Key os_v2_app_testkey123')
                && collect($request['filters'])->contains(fn ($f) => ($f['value'] ?? '') === 'kadivkategori')
                && collect($request['filters'])->contains(fn ($f) => ($f['value'] ?? '') === 'pegawai');
        });

        // Both pegawai & kasir + both kadivKategori receive DB notification
        $this->assertSame(1, DB::table('notifikasi')->where('untuk_pegawai_id', $this->pelapor->id)->count());
        $this->assertSame(1, DB::table('notifikasi')->where('untuk_pegawai_id', $this->kasir->id)->count());
        $this->assertSame(1, DB::table('notifikasi')->where('untuk_pegawai_id', $this->kadivTeknik->id)->count());
        $this->assertSame(1, DB::table('notifikasi')->where('untuk_pegawai_id', $this->kadivAdmin->id)->count());
    }

    public function test_mobile_pengaduan_and_notifikasi_endpoints_sync_with_postgresql(): void
    {
        Http::fake([
            'https://api.onesignal.com/notifications' => Http::response(['id' => 'os-2'], 200),
        ]);

        $controller = new ApiPegawaiController();

        // 1. Pegawai submits Pelanggaran Teknik complaint from mobile -> notifies ONLY Kadiv Teknik + Pelapor
        $storeReq = Request::create('/api/v1/pengaduan', 'POST', [
            'nik' => $this->pelapor->nik,
            'kategori' => 'Pelanggaran Teknik',
            'subjek' => 'Kebocoran Pipa Utama',
            'pesan' => 'Terjadi kebocoran di jalur distribusi timur.',
            'pihak_terlapor' => 'Oknum Lapangan',
        ]);
        $storeReq->attributes->set('auth_user', $this->pelapor);

        $storeRes = $controller->storePengaduan($storeReq);
        $this->assertSame(200, $storeRes->getStatusCode());
        $pengaduanId = json_decode($storeRes->getContent(), true)['data']['id'];

        $this->assertSame(1, DB::table('notifikasi')->where('untuk_pegawai_id', $this->kadivTeknik->id)->where('pengaduan_id', $pengaduanId)->count());
        $this->assertSame(0, DB::table('notifikasi')->where('untuk_pegawai_id', $this->kadivAdmin->id)->count());

        // 2. Kadiv Teknik fetches mobile notifications API & marks all read
        $notifReq = Request::create('/api/v1/notifikasi', 'GET');
        $notifReq->attributes->set('auth_user', $this->kadivTeknik);
        $notifPayload = json_decode($controller->getNotifikasi($notifReq)->getContent(), true);

        $this->assertTrue($notifPayload['success']);
        $this->assertSame(1, $notifPayload['unread_count']);
        $this->assertSame('pengaduan', $notifPayload['data'][0]['type']);
        $this->assertSame($pengaduanId, $notifPayload['data'][0]['pengaduan_id']);

        $readAllReq = Request::create('/api/v1/notifikasi/read-all', 'POST');
        $readAllReq->attributes->set('auth_user', $this->kadivTeknik);
        $readAllPayload = json_decode($controller->markAllNotifikasiRead($readAllReq)->getContent(), true);
        $this->assertTrue($readAllPayload['success']);
        $this->assertSame(1, $readAllPayload['updated_count']);

        // 3. Kadiv updates status to reviewKspi -> KSPI receives notification in PostgreSQL
        $updReq = Request::create("/api/v1/pengaduan/{$pengaduanId}/status", 'POST', [
            'status' => 'reviewKspi',
            'aksi' => 'Verifikasi (Terima), diteruskan ke KSPI',
            'catatan' => 'Valid secara teknis',
        ]);
        $updReq->attributes->set('auth_user', $this->kadivTeknik);
        $this->assertSame(200, $controller->updateStatusPengaduan($updReq, $pengaduanId)->getStatusCode());

        $this->assertSame(1, DB::table('notifikasi')->where('untuk_pegawai_id', $this->kspi->id)->where('pengaduan_id', $pengaduanId)->count());
    }

    public function test_onesignal_android_payload_hardening_and_whitespace_nik_guard(): void
    {
        Http::fake([
            'https://api.onesignal.com/notifications' => Http::response(['id' => 'os-3'], 200),
        ]);

        // Whitespace-only NIK must be ignored safely
        $this->assertFalse(OneSignalService::kirimNotifikasiPegawai('   ', 'Test', 'Body'));
        Http::assertNothingSent();

        $ok = OneSignalService::kirimNotifikasiPegawai(
            ' 1711001 ',
            'Insentif Diterbitkan',
            'Slip insentif periode NOVEMBER 2026 tersedia.',
            ['type' => 'insentif']
        );

        $this->assertTrue($ok);
        Http::assertSent(function ($request) {
            return $request['priority'] === 10
                && $request['android_visibility'] === 1
                && $request['existing_android_channel_id'] === 'simpeg_urgent_channel'
                && ! empty($request['android_group'])
                && $request['include_aliases']['external_id'] === ['1711001'];
        });
    }

    public function test_web_module_inputs_trigger_push_notifications_and_db_sync(): void
    {
        Http::fake([
            'https://api.onesignal.com/notifications' => Http::response(['id' => 'os-4'], 200),
        ]);

        Schema::dropIfExists('insentif');
        Schema::dropIfExists('tunjangan_pendidikan');
        Schema::dropIfExists('sanksi');
        Schema::dropIfExists('attendance');
        Schema::dropIfExists('pengumuman');

        Schema::create('insentif', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->string('judul')->nullable();
            $table->string('periode')->nullable();
            $table->integer('insentif_jabatan')->default(0);
            $table->integer('insentif_prestasi')->default(0);
            $table->integer('insentif_transportasi')->default(0);
            $table->integer('insentif_pangan')->default(0);
            $table->integer('insentif_bpjs_kesehatan')->default(0);
            $table->integer('insentif_perumahan')->default(0);
            $table->integer('insentif_bpjs_tenaga_kerja')->default(0);
            $table->integer('insentif_perusahaan')->default(0);
            $table->integer('lembur')->default(0);
            $table->integer('insentif_pajak')->default(0);
            $table->integer('insentif_air_minum')->default(0);
            $table->integer('insentif_komunikasi')->default(0);
            $table->integer('potongan_sanksi_perusahaan')->default(0);
            $table->integer('potongan_pmi_lain')->default(0);
            $table->integer('potongan_dapenma')->default(0);
            $table->integer('potongan_bpjs_tenaga_kerja')->default(0);
            $table->integer('potongan_perumahan')->default(0);
            $table->integer('potongan_insentif_perusahaan')->default(0);
            $table->integer('potongan_korpri')->default(0);
            $table->integer('potongan_pajak')->default(0);
            $table->integer('potongan_bpjs_kesehatan')->default(0);
            $table->integer('potongan_koperasi')->default(0);
            $table->integer('potongan_darma_wanita')->default(0);
            $table->integer('potongan_rekening_air_minum')->default(0);
            $table->integer('potongan_kas')->default(0);
            $table->integer('potongan_bank_bjb')->default(0);
            $table->integer('potongan_bank_bjbs')->default(0);
            $table->integer('potongan_bank_btn')->default(0);
            $table->integer('potongan_bank_bpr')->default(0);
            $table->integer('potongan_asuransi')->default(0);
            $table->integer('potongan_zakat_profesi')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('tunjangan_pendidikan', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->string('bulan_label')->nullable();
            $table->integer('gapok')->default(0);
            $table->integer('tunjangan_istri')->default(0);
            $table->integer('tunjangan_anak')->default(0);
            $table->integer('potongan_koperasi')->default(0);
            $table->integer('potongan_kas')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sanksi', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->string('jenis_sanksi')->nullable();
            $table->string('tanggal')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('tingkat')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('attendance', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->integer('tahun');
            $table->integer('bulan');
            $table->string('bulan_label')->nullable();
            $table->integer('hadir')->default(0);
            $table->integer('telat')->default(0);
            $table->integer('izin')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('pengumuman', function ($table) {
            $table->increments('id');
            $table->string('judul');
            $table->text('isi');
            $table->boolean('aktif')->default(false);
            $table->boolean('prioritas')->default(false);
            $table->boolean('disematkan')->default(false);
            $table->string('target_roles')->nullable();
            $table->timestamp('terbit_pada')->nullable();
            $table->timestamp('kedaluwarsa_pada')->nullable();
            $table->timestamps();
        });

        $this->withSession(['simpeg_user' => ['nik' => '1711254', 'nama_peg' => 'Heddy Kelana', 'userlevel' => '1']]);

        // 1. Insentif Pendidikan store -> push notif + notifikasi DB
        app(\App\Http\Controllers\InsentifPendidikanController::class)->store(Request::create('/insentif-pendidikan', 'POST', [
            'pegawai_nik' => $this->pelapor->nik,
            'pegawai_id' => $this->pelapor->id,
            'periode' => 'NOVEMBER 2026',
        ]));

        // 2. Tunjangan Pendidikan store -> push notif + notifikasi DB
        app(\App\Http\Controllers\TunjanganPendidikanController::class)->store(Request::create('/tunjangan-pendidikan', 'POST', [
            'pegawai_nik' => $this->pelapor->nik,
            'pegawai_id' => $this->pelapor->id,
            'bulan_label' => 'JULI 2026',
            'gapok' => 3000000,
        ]));

        // 3. Pengumuman toggleAktif (nonaktif -> aktif) -> push pengumuman + pengumuman_id
        $pengId = DB::table('pengumuman')->insertGetId([
            'judul' => 'Libur Bersama',
            'isi' => 'Besok libur operasional.',
            'aktif' => false,
            'target_roles' => '{pegawai}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(\App\Http\Controllers\PengumumanController::class)->toggleAktif($pengId);

        // 4. Sanksi & Absensi store (use numeric NIK 1711001 which satisfies integer validation and matches orWhere('nik', ...))
        app(\App\Http\Controllers\SanksiController::class)->store(Request::create('/sanksi', 'POST', [
            'pegawai_id' => 1711001,
            'jenis_sanksi' => 'Teguran Lisan',
            'tanggal' => '2026-11-26',
            'keterangan' => 'Terlambat berturut-turut',
        ]));
        app(\App\Http\Controllers\AbsensiController::class)->store(Request::create('/absensi', 'POST', [
            'pegawai_id' => 1711001,
            'tahun' => 2026,
            'bulan' => 11,
            'telat_a' => 0,
            'telat_b' => 0,
            'telat_c' => 0,
            'telat_d' => 0,
            'pulang_cepat' => 0,
            'no_in_out' => 0,
            'apel_hari_besar' => 0,
        ]));

        $notifTitles = DB::table('notifikasi')
            ->where('untuk_pegawai_id', $this->pelapor->id)
            ->pluck('judul')
            ->all();

        $this->assertContains('Insentif Diterbitkan', $notifTitles);
        $this->assertContains('Tunjangan Pendidikan Diterbitkan', $notifTitles);
        $this->assertContains('Libur Bersama', $notifTitles);
        $this->assertContains('Catatan Sanksi Kepegawaian', $notifTitles);
        $this->assertContains('Rekap Absensi Dicatat', $notifTitles);
    }
}
