<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditSecurityHardeningTest extends TestCase
{
    private string $pegawaiId = '11111111-1111-1111-1111-111111111111';
    private string $pegawaiLainId = '22222222-2222-2222-2222-222222222222';
    private string $sdmId = '33333333-3333-3333-3333-333333333333';
    private string $kspiId = '44444444-4444-4444-4444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        foreach ([
            'agenda',
            'dokumen_pegawai',
            'pengumuman_dibaca',
            'pengumuman',
            'notifikasi',
            'tasks',
            'sanksi',
            'sk_sanksi',
            'riwayat_investigasi_pengaduan',
            'riwayat_status_pengaduan',
            'pengaduan_pegawai',
            'pengajuan_cuti',
            'absensi_harian',
            'audit_logs',
            'pegawai',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('pegawai', function ($table) {
            $table->string('id')->primary();
            $table->string('nik')->unique();
            $table->string('name');
            $table->string('gelar')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('unit_kerja')->nullable();
            $table->string('unit_kerja_singkat')->nullable();
            $table->string('golongan')->nullable();
            $table->string('status')->default('Aktif');
            $table->string('role')->default('pegawai');
            $table->string('userlevel')->default('5');
            $table->string('branch_id')->nullable();
            $table->string('divisi_kadiv')->nullable();
            $table->string('alamat')->nullable();
            $table->string('no_telp')->nullable();
            $table->string('password')->nullable();
            $table->boolean('must_change_password')->default(false);
        });

        Schema::create('audit_logs', function ($table) {
            $table->increments('id');
            $table->string('aksi')->nullable();
            $table->string('modul')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('user_nik')->nullable();
            $table->string('user_nama')->nullable();
            $table->string('role')->nullable();
            $table->string('perangkat')->nullable();
            $table->timestamp('waktu')->nullable();
            $table->timestamps();
        });

        Schema::create('absensi_harian', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->string('tanggal');
            $table->string('jam_masuk')->nullable();
            $table->string('jam_pulang')->nullable();
            $table->string('status')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('foto_url')->nullable();
            $table->string('lat')->nullable();
            $table->string('lng')->nullable();
            $table->timestamps();
        });

        Schema::create('pengajuan_cuti', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->string('nama_pegawai')->nullable();
            $table->string('jenis');
            $table->string('no_surat')->nullable();
            $table->string('tanggal_mulai');
            $table->string('tanggal_selesai');
            $table->text('alasan');
            $table->string('alamat_cuti')->nullable();
            $table->string('no_telp')->nullable();
            $table->string('status')->default('PENDING');
            $table->string('diputuskan_oleh')->nullable();
            $table->text('catatan_approver')->nullable();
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
            $table->timestamp('tanggal_pengaduan')->nullable();
            $table->string('pihak_terlapor')->nullable();
            $table->string('nik_pelaku')->nullable();
            $table->string('jabatan_pelaku')->nullable();
            $table->boolean('anonim')->default(false);
            $table->string('status')->default('menungguKadiv');
            $table->string('keputusan_kadiv')->nullable();
            $table->text('catatan_kadiv')->nullable();
            $table->string('keputusan_dirut_tahap1')->nullable();
            $table->text('catatan_dirut_tahap1')->nullable();
            $table->string('keputusan_dirut_tahap2')->nullable();
            $table->text('catatan_dirut_tahap2')->nullable();
            $table->text('catatan_peninjauan_kembali')->nullable();
            $table->string('eksekutor')->nullable();
            $table->string('executor_id')->nullable();
            $table->string('eksekutor_divisi_kadiv')->nullable();
            $table->string('eksekutor_tindak_lanjut')->nullable();
            $table->string('eksekutor_tindak_lanjut_divisi_kadiv')->nullable();
            $table->string('petugas_investigasi')->nullable();
            $table->string('kesimpulan_investigasi')->nullable();
            $table->text('hasil_investigasi')->nullable();
            $table->text('surat_rekomendasi')->nullable();
            $table->timestamp('tanggal_hasil_investigasi')->nullable();
            $table->text('foto_bukti')->nullable();
            $table->text('dokumen_pendukung')->nullable();
            $table->text('video_bukti')->nullable();
            $table->text('voice_note')->nullable();
            $table->text('investigasi_foto')->nullable();
            $table->text('investigasi_video')->nullable();
            $table->text('investigasi_voice')->nullable();
            $table->text('investigasi_dokumen')->nullable();
            $table->text('hasil_foto')->nullable();
            $table->text('hasil_dokumen')->nullable();
            $table->text('hasil_voice')->nullable();
            $table->text('hasil_video')->nullable();
            $table->string('nomor_surat_putusan')->nullable();
            $table->string('jenis_sanksi')->nullable();
            $table->string('file_surat_putusan')->nullable();
            $table->text('catatan_sdm')->nullable();
            $table->string('tanggal_surat_putusan')->nullable();
            $table->string('arsip_pada_tahap')->nullable();
            $table->string('alasan_arsip')->nullable();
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

        Schema::create('sk_sanksi', function ($table) {
            $table->increments('id');
            $table->string('nomor_sk');
            $table->integer('pengaduan_id')->nullable();
            $table->string('pegawai_id')->nullable();
            $table->string('nik')->nullable();
            $table->string('nama_pegawai')->nullable();
            $table->string('jenis_sanksi')->nullable();
            $table->string('tingkat')->nullable();
            $table->string('jabatan_lama')->nullable();
            $table->string('jabatan_baru')->nullable();
            $table->string('golongan_lama')->nullable();
            $table->string('golongan_baru')->nullable();
            $table->integer('nominal_penurunan_gaji')->default(0);
            $table->string('tanggal_berlaku')->nullable();
            $table->text('ringkasan_pelanggaran')->nullable();
            $table->boolean('validasi_lisan_dirut')->default(false);
            $table->string('disetujui_oleh')->nullable();
            $table->text('dokumen')->nullable();
            $table->string('diterbitkan_oleh')->nullable();
            $table->timestamps();
        });

        Schema::create('sanksi', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->integer('sk_sanksi_id')->nullable();
            $table->string('jenis_sanksi')->nullable();
            $table->string('tanggal')->nullable();
            $table->text('keterangan')->nullable();
            $table->string('tingkat')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('notifikasi', function ($table) {
            $table->increments('id');
            $table->string('untuk_pegawai_id');
            $table->string('judul')->nullable();
            $table->text('pesan')->nullable();
            $table->boolean('dibaca')->default(false);
            $table->timestamp('waktu')->nullable();
            $table->integer('pengumuman_id')->nullable();
            $table->integer('pengaduan_id')->nullable();
            $table->integer('task_id')->nullable();
            $table->timestamps();
        });

        Schema::create('tasks', function ($table) {
            $table->increments('id');
            $table->integer('pengaduan_id')->nullable();
            $table->string('assigned_to')->nullable();
            $table->string('assigned_by')->nullable();
            $table->string('assigned_by_name')->nullable();
            $table->string('title')->nullable();
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('status')->nullable();
            $table->text('notes')->nullable();
            $table->text('proof_files')->nullable();
            $table->timestamps();
        });

        Schema::create('pengumuman', function ($table) {
            $table->increments('id');
            $table->string('judul');
            $table->text('isi');
            $table->boolean('prioritas')->default(false);
            $table->boolean('disematkan')->default(false);
            $table->boolean('aktif')->default(true);
            $table->text('target_roles')->nullable();
            $table->string('pembuat')->nullable();
            $table->string('pembuat_id')->nullable();
            $table->timestamp('terbit_pada')->nullable();
            $table->timestamp('kedaluwarsa_pada')->nullable();
            $table->text('lampiran_url')->nullable();
            $table->string('lampiran_nama')->nullable();
            $table->timestamps();
        });

        Schema::create('pengumuman_dibaca', function ($table) {
            $table->increments('id');
            $table->integer('pengumuman_id');
            $table->string('pegawai_id');
            $table->timestamp('dibaca_pada')->nullable();
        });

        Schema::create('dokumen_pegawai', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id')->nullable();
            $table->string('judul');
            $table->string('kategori');
            $table->text('file_url');
            $table->string('file_nama')->nullable();
            $table->string('diunggah_oleh')->nullable();
            $table->string('nomor')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('agenda', function ($table) {
            $table->increments('id');
            $table->string('judul');
            $table->text('deskripsi')->nullable();
            $table->date('tanggal');
            $table->string('waktu')->nullable();
            $table->string('lokasi')->nullable();
            $table->string('dibuat_oleh')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        DB::table('pegawai')->insert([
            [
                'id' => $this->pegawaiId,
                'nik' => '1711179',
                'name' => 'Andi Pegawai',
                'role' => 'pegawai',
                'userlevel' => '5',
                'password' => password_hash('Rahasia123', PASSWORD_BCRYPT),
            ],
            [
                'id' => $this->pegawaiLainId,
                'nik' => '1711180',
                'name' => 'Budi Lain',
                'role' => 'pegawai',
                'userlevel' => '5',
                'password' => password_hash('Rahasia123', PASSWORD_BCRYPT),
            ],
            [
                'id' => $this->sdmId,
                'nik' => '1700001',
                'name' => 'Admin SDM',
                'role' => 'sdm',
                'userlevel' => '1',
                'password' => password_hash('SdmKuat123', PASSWORD_BCRYPT),
            ],
            [
                'id' => $this->kspiId,
                'nik' => '1700002',
                'name' => 'Ketua KSPI',
                'role' => 'kspi',
                'userlevel' => '2',
                'password' => password_hash('KspiKuat123', PASSWORD_BCRYPT),
            ],
        ]);
    }

    private function makeJwt(string $id, string $nik, int $expOffset = 3600): string
    {
        $secret = config('services.simpeg.jwt_secret') ?: env('JWT_SECRET') ?: config('app.key');
        if (empty($secret)) {
            config(['app.key' => 'base64:' . base64_encode('simpeg-audit-test-secret-32-bytes!')]);
            $secret = config('app.key');
        }

        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode([
            'sub' => $id,
            'nik' => $nik,
            'iat' => time(),
            'exp' => time() + $expOffset,
        ])), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$payload", $secret, true)), '+/', '-_'), '=');

        return "$header.$payload.$sig";
    }

    public function test_x_nik_and_static_api_key_without_bearer_jwt_are_rejected_401(): void
    {
        $res = $this->withHeaders([
            'X-API-KEY' => 'any-static-key',
            'X-NIK' => '1711179',
        ])->getJson('/api/v1/profile');

        $res->assertStatus(401);
    }

    public function test_plain_pegawai_cannot_update_pengaduan_status_403(): void
    {
        $pengaduanId = DB::table('pengaduan_pegawai')->insertGetId([
            'nomor_pengaduan' => 'PGD-TEST-001',
            'pelapor_id' => $this->pegawaiLainId,
            'nik' => '1711180',
            'nama_pegawai' => 'Budi Lain',
            'kategori' => 'Pelanggaran Administrasi',
            'judul' => 'Laporan Uji',
            'deskripsi' => 'Isi laporan',
            'status' => 'menungguKadiv',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = $this->makeJwt($this->pegawaiId, '1711179');
        $res = $this->withToken($token)->postJson("/api/v1/pengaduan/{$pengaduanId}/status", [
            'status' => 'selesai',
            'keputusan_dirut_tahap2' => 'terima',
        ]);

        $res->assertStatus(403);
    }

    public function test_sk_sanksi_enforces_rbac_and_prevents_idor(): void
    {
        DB::table('sk_sanksi')->insert([
            [
                'nomor_sk' => 'SK-001',
                'nik' => '1711179',
                'nama_pegawai' => 'Andi Pegawai',
                'jenis_sanksi' => 'Teguran Lisan',
                'created_at' => now(),
            ],
            [
                'nomor_sk' => 'SK-002',
                'nik' => '1711180',
                'nama_pegawai' => 'Budi Lain',
                'jenis_sanksi' => 'Surat Peringatan I',
                'created_at' => now(),
            ],
        ]);

        $pegawaiToken = $this->makeJwt($this->pegawaiId, '1711179');

        // Pegawai dilarang menerbitkan SK Sanksi
        $this->withToken($pegawaiToken)->postJson('/api/v1/sk-sanksi', [
            'nik' => '1711180',
            'jenis_sanksi' => 'SP3 Palsu',
        ])->assertStatus(403);

        // Pegawai dilarang mengintip SK Sanksi NIK pegawai lain
        $this->withToken($pegawaiToken)->getJson('/api/v1/sk-sanksi?nik=1711180')
            ->assertStatus(403);

        // Pegawai hanya menerima SK Sanksi miliknya sendiri pada list scoped
        $ownList = $this->withToken($pegawaiToken)->getJson('/api/v1/sk-sanksi');
        $ownList->assertStatus(200);
        $this->assertCount(1, $ownList->json('data'));
        $this->assertSame('1711179', $ownList->json('data.0.nik'));
    }

    public function test_ganti_password_rejects_empty_and_default_secrets_and_accepts_valid_old_password(): void
    {
        $token = $this->makeJwt($this->pegawaiId, '1711179');

        // Kosong password lama -> 422
        $this->withToken($token)->postJson('/api/v1/ganti-password', [
            'old_password' => '',
            'new_password' => 'BaruKuat123',
        ])->assertStatus(422);

        // Password lama pakai 'password' atau NIK -> 400
        $this->withToken($token)->postJson('/api/v1/ganti-password', [
            'old_password' => 'password',
            'new_password' => 'BaruKuat123',
        ])->assertStatus(400);

        $this->withToken($token)->postJson('/api/v1/ganti-password', [
            'old_password' => '1711179',
            'new_password' => 'BaruKuat123',
        ])->assertStatus(400);

        // Password lama benar -> 200 dan hash DB diperbarui
        $this->withToken($token)->postJson('/api/v1/ganti-password', [
            'old_password' => 'Rahasia123',
            'new_password' => 'BaruKuat123',
        ])->assertStatus(200)->assertJsonPath('success', true);

        $updatedHash = DB::table('pegawai')->where('id', $this->pegawaiId)->value('password');
        $this->assertTrue(password_verify('BaruKuat123', $updatedHash));
    }

    public function test_anonymous_pengaduan_is_masked_in_role_scope(): void
    {
        DB::table('pengaduan_pegawai')->insert([
            'nomor_pengaduan' => 'PGD-ANON-1',
            'pelapor_id' => $this->pegawaiId,
            'nik' => '1711179',
            'nama_pegawai' => 'Andi Pegawai',
            'kategori' => 'Pelanggaran Administrasi',
            'judul' => 'Pelanggaran Rahasia',
            'deskripsi' => 'Detail rahasia',
            'anonim' => true,
            'status' => 'reviewKspi',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $kspiToken = $this->makeJwt($this->kspiId, '1700002');
        $res = $this->withToken($kspiToken)->getJson('/api/v1/pengaduan?scope=role');
        $res->assertStatus(200);

        $row = collect($res->json('data'))->firstWhere('nomor_pengaduan', 'PGD-ANON-1');
        $this->assertNotNull($row);
        $this->assertSame('Anonim', $row['nama_pegawai']);
        $this->assertSame('Anonim', $row['nik']);
        $this->assertNull($row['pelapor_id']);
    }

    public function test_storage_route_blocks_path_traversal_and_dotfiles(): void
    {
        $this->get('/api/v1/storage/../../.env')->assertStatus(403);
        $this->get('/api/v1/storage/.env')->assertStatus(403);
    }

    public function test_duplicate_checkin_returns_409_and_excess_annual_leave_returns_422(): void
    {
        $token = $this->makeJwt($this->pegawaiId, '1711179');

        $this->withToken($token)->postJson('/api/v1/absensi/checkin', [
            'keterangan' => 'Hadir Pagi',
        ])->assertStatus(200);

        $this->withToken($token)->postJson('/api/v1/absensi/checkin', [
            'keterangan' => 'Coba Double Checkin',
        ])->assertStatus(409);

        // Pengajuan cuti tahunan 15 hari melebihi kuota 12 hari/tahun -> 422
        $resCuti = $this->withToken($token)->postJson('/api/v1/cuti', [
            'jenis' => 'Cuti Tahunan',
            'tanggal_mulai' => '2026-12-01',
            'tanggal_selesai' => '2026-12-15',
            'alasan' => 'Liburan akhir tahun',
        ]);

        $resCuti->assertStatus(422);
    }

    public function test_sdm_terbitkan_sk_preserves_all_dokumen_keys_and_completes_pengaduan(): void
    {
        $pengaduanId = DB::table('pengaduan_pegawai')->insertGetId([
            'nomor_pengaduan' => 'PGD-SDM-001',
            'pelapor_id' => $this->pegawaiId,
            'nik' => '1711179',
            'nama_pegawai' => 'Andi Pegawai',
            'nik_pelaku' => '1711180',
            'pihak_terlapor' => 'Budi Lain',
            'kategori' => 'Pelanggaran Administrasi',
            'judul' => 'Pelanggaran Kehadiran',
            'deskripsi' => 'Terlambat 5 kali',
            'status' => 'menungguSdm',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sdmToken = $this->makeJwt($this->sdmId, '1700001');

        // 1. Terbitkan SK Sanksi dengan 4 dokumen lengkap
        $this->withToken($sdmToken)->postJson('/api/v1/sk-sanksi', [
            'nomor_sk' => 'SK-202611-901',
            'pengaduan_id' => $pengaduanId,
            'nik' => '1711180',
            'nama_pegawai' => 'Budi Lain',
            'jenis_sanksi' => 'Penurunan Jabatan',
            'dokumen' => [
                'sk' => ['data:application/pdf;name=sk.pdf;base64,JVBERi0x'],
                'bukti_pelanggaran' => ['data:application/pdf;name=bukti.pdf;base64,JVBERi0x'],
                'hasil_investigasi_spi' => ['data:application/pdf;name=spi.pdf;base64,JVBERi0x'],
                'keputusan_direksi' => ['data:application/pdf;name=dirut.pdf;base64,JVBERi0x'],
            ],
        ])->assertStatus(200);

        // 2. Selesaikan pengaduan oleh SDM
        $this->withToken($sdmToken)->postJson("/api/v1/pengaduan/{$pengaduanId}/status", [
            'status' => 'selesai',
            'aksi' => 'Menerbitkan Surat Putusan Sanksi No. SK-202611-901 (Penurunan Jabatan)',
            'catatan' => 'SK SK-202611-901 diterbitkan',
            'extra' => [
                'nomor_surat_putusan' => 'SK-202611-901',
                'jenis_sanksi' => 'Penurunan Jabatan',
                'file_surat_putusan' => 'data:application/pdf;name=sk.pdf;base64,JVBERi0x',
            ],
        ])->assertStatus(200)->assertJsonPath('data.status', 'selesai');

        $sk = DB::table('sk_sanksi')->where('pengaduan_id', $pengaduanId)->first();
        $this->assertNotNull($sk);
        $dok = json_decode((string) $sk->dokumen, true);
        $this->assertNotEmpty($dok['sk'] ?? []);
        $this->assertNotEmpty($dok['bukti_pelanggaran'] ?? []);
        $this->assertNotEmpty($dok['hasil_investigasi_spi'] ?? []);
        $this->assertNotEmpty($dok['keputusan_direksi'] ?? []);
        $this->assertSame('selesai', DB::table('pengaduan_pegawai')->where('id', $pengaduanId)->value('status'));

        // Pastikan SK Sanksi yang diterbitkan dari Mobile ikut masuk ke tabel `sanksi` (tanpa duplikat) dan ditandai "Dari Pengaduan"
        $sanksiRows = DB::table('sanksi')->where('pegawai_id', $this->pegawaiLainId)->get();
        $this->assertCount(1, $sanksiRows);
        $this->assertSame((int) $sk->id, (int) $sanksiRows->first()->sk_sanksi_id);

        // Tambah 1 sanksi manual di luar pengaduan untuk menguji penanda sumber
        DB::table('sanksi')->insert([
            'pegawai_id' => $this->pegawaiLainId,
            'jenis_sanksi' => 'Teguran Lisan',
            'tanggal' => '2026-11-10',
            'keterangan' => 'Evaluasi kedisiplinan apel',
            'tingkat' => 'Ringan',
            'created_at' => now(),
        ]);

        $sanksiApi = $this->withToken($sdmToken)->getJson('/api/v1/sanksi?nik=1711180');
        $sanksiApi->assertStatus(200);
        $apiRows = collect($sanksiApi->json('data'));
        $this->assertCount(2, $apiRows);
        $fromPengaduan = $apiRows->firstWhere('is_dari_pengaduan', true);
        $fromManual = $apiRows->firstWhere('is_dari_pengaduan', false);
        $this->assertNotNull($fromPengaduan);
        $this->assertSame('Dari Pengaduan', $fromPengaduan['sumber_label']);
        $this->assertSame('SK-202611-901', $fromPengaduan['nomor_sk']);
        $this->assertNotNull($fromManual);
        $this->assertSame('Di Luar Pengaduan', $fromManual['sumber_label']);

        // Pastikan SDM menerima notifikasi Selesai & /api/v1/notifikasi membawa status terkini 'selesai'
        $notifList = $this->withToken($sdmToken)->getJson('/api/v1/notifikasi');
        $notifList->assertStatus(200);
        $latest = collect($notifList->json('data'))->firstWhere('pengaduan_id', $pengaduanId);
        $this->assertNotNull($latest);
        $this->assertSame('selesai', $latest['pengaduan_status']);
        $this->assertStringContainsString('Selesai', $latest['judul']);
    }

    public function test_pengumuman_dokumen_agenda_crud_and_rbac_persist_to_db(): void
    {
        $sdmToken = $this->makeJwt($this->sdmId, '1700001');
        $pegawaiToken = $this->makeJwt($this->pegawaiId, '1711179');

        // 1. Pengumuman CRUD + RBAC
        $this->withToken($pegawaiToken)->postJson('/api/v1/pengumuman', [
            'judul' => 'Tidak Boleh',
            'isi' => 'Isi pengumuman pegawai biasa',
        ])->assertStatus(403);

        $createPeng = $this->withToken($sdmToken)->postJson('/api/v1/pengumuman', [
            'judul' => 'Libur Nasional',
            'isi' => 'Besok libur nasional.',
            'prioritas' => 'penting',
            'disematkan' => true,
            'aktif' => true,
            'target_roles' => ['pegawai', 'sdm'],
        ])->assertStatus(200);
        $pengId = (int) $createPeng->json('data.id');
        $this->assertGreaterThan(0, $pengId);

        $this->withToken($sdmToken)->putJson("/api/v1/pengumuman/{$pengId}", [
            'judul' => 'Libur Nasional Revisi',
            'isi' => 'Besok cuti bersama.',
            'prioritas' => 'umum',
            'disematkan' => false,
            'target_roles' => ['pegawai'],
        ])->assertStatus(200);

        $this->withToken($sdmToken)->patchJson("/api/v1/pengumuman/{$pengId}/status", [
            'aktif' => false,
        ])->assertStatus(200);

        // scope=all hanya untuk SDM menampilkan yang non-aktif
        $sdmList = $this->withToken($sdmToken)->getJson('/api/v1/pengumuman?scope=all')
            ->assertStatus(200);
        $this->assertNotNull(collect($sdmList->json('data'))->firstWhere('id', $pengId));

        $pegList = $this->withToken($pegawaiToken)->getJson('/api/v1/pengumuman?scope=all')
            ->assertStatus(200);
        $this->assertNull(collect($pegList->json('data'))->firstWhere('id', $pengId));

        $this->withToken($sdmToken)->deleteJson("/api/v1/pengumuman/{$pengId}")
            ->assertStatus(200);

        // 2. Dokumen CRUD + Data URI download
        $this->withToken($pegawaiToken)->postJson('/api/v1/dokumen', [
            'judul' => 'SK Palsu',
            'kategori' => 'SK',
            'file_url' => 'data:application/pdf;base64,JVBERi0x',
            'file_nama' => 'sk.pdf',
        ])->assertStatus(403);

        $createDok = $this->withToken($sdmToken)->postJson('/api/v1/dokumen', [
            'pegawai_id' => '1711179',
            'judul' => 'SK Kenaikan Pangkat',
            'kategori' => 'SK',
            'nomor' => 'SK-2026-01',
            'file_url' => 'data:application/pdf;base64,JVBERi0xLjQK',
            'file_nama' => 'sk_pangkat.pdf',
            'diunggah_oleh' => 'Admin SDM',
        ])->assertStatus(200);
        $dokId = (int) $createDok->json('data.id');

        $dlRes = $this->withToken($pegawaiToken)->get("/api/v1/dokumen/{$dokId}/download");
        $dlRes->assertStatus(200);
        $this->assertSame('%PDF-1.4', trim($dlRes->getContent()));

        $this->withToken($sdmToken)->deleteJson("/api/v1/dokumen/{$dokId}")
            ->assertStatus(200);

        // 3. Agenda CRUD + RBAC
        $this->withToken($pegawaiToken)->postJson('/api/v1/agenda', [
            'judul' => 'Agenda Ilegal',
            'tanggal' => '2026-11-28',
        ])->assertStatus(403);

        $createAgenda = $this->withToken($sdmToken)->postJson('/api/v1/agenda', [
            'judul' => 'Rapat Evaluasi',
            'tanggal' => '2026-11-28',
            'waktu' => '09:00 WIB',
            'lokasi' => 'Ruang Rapat',
        ])->assertStatus(200);
        $agendaId = (int) $createAgenda->json('data.id');

        $agendaList = $this->withToken($pegawaiToken)->getJson('/api/v1/agenda?tahun=2026&bulan=11')
            ->assertStatus(200);
        $this->assertNotNull(collect($agendaList->json('data'))->firstWhere('id', $agendaId));

        $this->withToken($sdmToken)->deleteJson("/api/v1/agenda/{$agendaId}")
            ->assertStatus(200);
    }

    public function test_tasks_api_enforces_ownership_and_updates_status(): void
    {
        $pgdId = DB::table('pengaduan_pegawai')->insertGetId([
            'nomor_pengaduan' => 'PGD-TASK-001',
            'pelapor_id' => $this->pegawaiId,
            'nik' => '1711179',
            'nama_pegawai' => 'Andi Pegawai',
            'pihak_terlapor' => 'Budi Lain',
            'kategori' => 'Disiplin',
            'judul' => 'Tugas Investigasi',
            'deskripsi' => 'Investigasi pelanggaran',
            'status' => 'investigasiBerjalan',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $taskId = DB::table('tasks')->insertGetId([
            'pengaduan_id' => $pgdId,
            'assigned_to' => $this->pegawaiId,
            'assigned_by' => $this->kspiId,
            'assigned_by_name' => 'Ketua KSPI',
            'title' => 'Investigasi Lapangan',
            'category' => 'Disiplin',
            'status' => 'Menunggu',
            'is_active' => true,
            'proof_files' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ownerToken = $this->makeJwt($this->pegawaiId, '1711179');
        $otherToken = $this->makeJwt($this->pegawaiLainId, '1711180');

        // Pegawai lain tidak menerima tugas orang lain dan ditolak update 403
        $otherTasks = $this->withToken($otherToken)->getJson('/api/v1/tasks')->assertStatus(200);
        $this->assertCount(0, $otherTasks->json('data'));

        $this->withToken($otherToken)->postJson("/api/v1/tasks/{$taskId}/status", [
            'status' => 'Selesai',
        ])->assertStatus(403);

        // Assignee menerima task dan bisa menyelesaikan task
        $ownerTasks = $this->withToken($ownerToken)->getJson('/api/v1/tasks')->assertStatus(200);
        $this->assertCount(1, $ownerTasks->json('data'));

        $this->withToken($ownerToken)->postJson("/api/v1/tasks/{$taskId}/status", [
            'status' => 'Selesai',
            'notes' => 'Investigasi selesai',
            'proof_files' => ['data:application/pdf;name=bukti.pdf;base64,JVBERi0x'],
        ])->assertStatus(200);

        $this->assertSame('Selesai', DB::table('tasks')->where('id', $taskId)->value('status'));
        $this->assertSame('menungguReviewKspi', DB::table('pengaduan_pegawai')->where('id', $pgdId)->value('status'));
    }

    public function test_reverse_proxy_headers_generate_https_storage_urls(): void
    {
        DB::table('pengumuman')->insert([
            'judul' => 'Pengumuman HTTPS Dokploy',
            'isi' => 'Verifikasi URL lampiran lewat reverse proxy.',
            'prioritas' => false,
            'disematkan' => false,
            'aktif' => true,
            'lampiran_url' => '/storage/pengumuman/banner.png',
            'lampiran_nama' => 'banner.png',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = $this->makeJwt($this->pegawaiId, '1711179');

        $response = $this->withToken($token)
            ->withHeaders([
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'simpeg.pdamindramayu.co.id',
                'X-Forwarded-Port' => '443',
            ])
            ->getJson('/api/v1/pengumuman')
            ->assertStatus(200);

        $item = collect($response->json('data'))->firstWhere('judul', 'Pengumuman HTTPS Dokploy');
        $this->assertNotNull($item);
        $this->assertSame(
            'https://simpeg.pdamindramayu.co.id/api/v1/storage/pengumuman/banner.png',
            $item['lampiran_url'] ?? null
        );
    }

    public function test_login_validates_turnstile_token_with_secret_key(): void
    {
        config([
            'services.turnstile.secret_key' => 'test-turnstile-secret',
            'app.key' => 'base64:' . base64_encode('simpeg-audit-test-secret-32-bytes!'),
        ]);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => function ($request) {
                $token = $request['response'] ?? '';
                return Http::response([
                    'success' => $token === 'valid-cf-token',
                ], 200);
            },
        ]);

        // 1. Token Turnstile tidak valid ditolak 422
        $this->postJson('/api/v1/login', [
            'nik' => '1711179',
            'password' => 'Rahasia123',
            'captcha_token' => 'invalid-cf-token',
        ])->assertStatus(422);

        // 2. Token Turnstile valid diterima dan mengirim secret + response ke Cloudflare
        $this->postJson('/api/v1/login', [
            'nik' => '1711179',
            'password' => 'Rahasia123',
            'captcha_token' => 'valid-cf-token',
        ])->assertStatus(200)
          ->assertJsonPath('success', true);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && ($request['secret'] ?? '') === 'test-turnstile-secret'
                && ($request['response'] ?? '') === 'valid-cf-token';
        });

        // 3. Pada environment production, token kosong wajib ditolak 422
        $originalEnv = app()->environment();
        app()->instance('env', 'production');
        try {
            $this->postJson('/api/v1/login', [
                'nik' => '1711179',
                'password' => 'Rahasia123',
            ])->assertStatus(422);
        } finally {
            app()->instance('env', $originalEnv);
        }
    }

    public function test_hitung_insentif_pendidikan_reads_from_payroll_table(): void
    {
        Schema::dropIfExists('payroll');
        Schema::create('payroll', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->integer('bulan');
            $table->integer('tahun');
            $table->decimal('tunjangan_jabatan', 15, 2)->default(0);
            $table->decimal('tunjangan_prestasi', 15, 2)->default(0);
            $table->decimal('tunjangan_transportasi', 15, 2)->default(0);
            $table->decimal('tunjangan_pangan', 15, 2)->default(0);
            $table->decimal('tunjangan_bpjs_kesehatan', 15, 2)->default(0);
            $table->decimal('tunjangan_perumahan', 15, 2)->default(0);
            $table->decimal('tunjangan_bpjs_tenaga_kerja', 15, 2)->default(0);
            $table->decimal('tunjangan_perusahaan', 15, 2)->default(0);
            $table->decimal('lembur', 15, 2)->default(0);
            $table->decimal('tunjangan_pajak', 15, 2)->default(0);
            $table->decimal('tunjangan_air_minum', 15, 2)->default(0);
            $table->decimal('tunjangan_komunikasi', 15, 2)->default(0);
            $table->decimal('potongan_sanksi_perusahaan', 15, 2)->default(0);
            $table->decimal('potongan_trandist_pmi_lain', 15, 2)->default(0);
            $table->decimal('potongan_dapenma', 15, 2)->default(0);
            $table->decimal('potongan_bpjs_tenaga_kerja', 15, 2)->default(0);
            $table->decimal('potongan_perumahan', 15, 2)->default(0);
            $table->decimal('potongan_tunjangan_perusahaan', 15, 2)->default(0);
            $table->decimal('potongan_korpri', 15, 2)->default(0);
            $table->decimal('potongan_pajak', 15, 2)->default(0);
            $table->decimal('potongan_bpjs_kesehatan', 15, 2)->default(0);
            $table->decimal('potongan_koperasi', 15, 2)->default(0);
            $table->decimal('potongan_darma_wanita', 15, 2)->default(0);
            $table->decimal('potongan_rekening_air_minum', 15, 2)->default(0);
            $table->decimal('potongan_kas', 15, 2)->default(0);
            $table->decimal('potongan_bank_bjb', 15, 2)->default(0);
            $table->decimal('potongan_bank_bjbs', 15, 2)->default(0);
            $table->decimal('potongan_bank_btn', 15, 2)->default(0);
            $table->decimal('potongan_bank_bpr', 15, 2)->default(0);
            $table->decimal('potongan_asuransi', 15, 2)->default(0);
            $table->decimal('potongan_zakat_profesi', 15, 2)->default(0);
            $table->timestamps();
        });

        DB::table('payroll')->insert([
            'pegawai_id' => $this->pegawaiId,
            'bulan' => 5,
            'tahun' => 2026,
            'tunjangan_jabatan' => 450000,
            'tunjangan_prestasi' => 300000,
            'potongan_koperasi' => 100000,
        ]);

        DB::table('payroll')->insert([
            'pegawai_id' => $this->pegawaiId,
            'bulan' => 6,
            'tahun' => 2026,
            'tunjangan_jabatan' => 750000,
            'tunjangan_prestasi' => 500000,
            'tunjangan_transportasi' => 250000,
            'lembur' => 125000,
            'potongan_tunjangan_perusahaan' => 80000,
            'potongan_koperasi' => 150000,
            'potongan_bank_bjb' => 400000,
        ]);

        // Login web session sebagai SDM (userlevel 1)
        $sessionUser = [
            'id' => $this->sdmId,
            'nik' => '1700001',
            'nama' => 'Admin SDM',
            'role' => 'sdm',
            'userlevel' => '1',
        ];

        // 1. Tanpa parameter periode -> ambil payroll terbaru (Juni 2026)
        $resLatest = $this->withSession(['simpeg_user' => $sessionUser])
            ->getJson('/insentif-pendidikan/ajax/hitung-insentif/1711179')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'payroll')
            ->assertJsonPath('values.insentif_jabatan', 750000)
            ->assertJsonPath('values.insentif_prestasi', 500000)
            ->assertJsonPath('values.insentif_transportasi', 250000)
            ->assertJsonPath('values.lembur', 125000)
            ->assertJsonPath('values.potongan_insentif_perusahaan', 80000)
            ->assertJsonPath('values.potongan_koperasi', 150000)
            ->assertJsonPath('values.potongan_bank_bjb', 400000);

        $this->assertStringContainsString('2026', (string) $resLatest->json('periode_sumber'));

        // 2. Dengan parameter bulan=5&tahun=2026 -> ambil payroll spesifik Mei 2026
        $this->withSession(['simpeg_user' => $sessionUser])
            ->getJson('/insentif-pendidikan/ajax/hitung-insentif/1711179?bulan=5&tahun=2026')
            ->assertStatus(200)
            ->assertJsonPath('values.insentif_jabatan', 450000)
            ->assertJsonPath('values.potongan_koperasi', 100000);

        Schema::dropIfExists('payroll');
    }

    public function test_dashboard_executive_stats_computes_thr_and_tunjangan_pendidikan(): void
    {
        if (! Schema::hasColumn('pegawai', 'created_at')) {
            Schema::table('pegawai', function ($table) {
                $table->timestamps();
            });
        }

        foreach (['payroll', 'thr', 'tunjangan_pendidikan'] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('payroll', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->integer('bulan');
            $table->integer('tahun');
            $table->string('status')->default('terbit');
            $table->decimal('gapok', 15, 2)->default(0);
            $table->decimal('total_pendapatan', 15, 2)->default(0);
            $table->decimal('total_potongan', 15, 2)->default(0);
            $table->decimal('gaji_bersih', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('thr', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->integer('tahun');
            $table->string('status')->default('draft');
            $table->decimal('total_pendapatan', 15, 2)->default(0);
            $table->decimal('total_potongan_pendapatan', 15, 2)->default(0);
            $table->decimal('total_potongan_non_pendapatan', 15, 2)->default(0);
            $table->decimal('thr_diterima', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('tunjangan_pendidikan', function ($table) {
            $table->increments('id');
            $table->string('pegawai_id');
            $table->string('bulan_label')->nullable();
            $table->decimal('gapok', 15, 2)->default(0);
            $table->decimal('tunjangan_istri', 15, 2)->default(0);
            $table->decimal('tunjangan_anak', 15, 2)->default(0);
            $table->decimal('potongan_koperasi', 15, 2)->default(0);
            $table->decimal('potongan_kas', 15, 2)->default(0);
            $table->timestamps();
        });

        DB::table('payroll')->insert([
            'pegawai_id' => $this->pegawaiId,
            'bulan' => 7,
            'tahun' => 2026,
            'status' => 'terbit',
            'gapok' => 4000000,
            'total_pendapatan' => 5500000,
            'total_potongan' => 500000,
            'gaji_bersih' => 5000000,
        ]);

        // 1 THR terbit (dihitung) & 1 THR draft (tidak boleh dihitung)
        DB::table('thr')->insert([
            'pegawai_id' => $this->pegawaiId,
            'tahun' => 2026,
            'status' => 'terbit',
            'total_pendapatan' => 5000000,
            'thr_diterima' => 4750000,
        ]);
        DB::table('thr')->insert([
            'pegawai_id' => $this->pegawaiLainId,
            'tahun' => 2026,
            'status' => 'draft',
            'total_pendapatan' => 4000000,
            'thr_diterima' => 3800000,
        ]);

        // 1 Tunjangan Pendidikan 2026 (dihitung: 4.000.000 + 400.000 + 200.000 - 150.000 - 50.000 = 4.400.000) & 1 tahun 2025 (diabaikan)
        DB::table('tunjangan_pendidikan')->insert([
            'pegawai_id' => $this->pegawaiId,
            'bulan_label' => 'JULI 2026',
            'gapok' => 4000000,
            'tunjangan_istri' => 400000,
            'tunjangan_anak' => 200000,
            'potongan_koperasi' => 150000,
            'potongan_kas' => 50000,
            'created_at' => now(),
        ]);
        DB::table('tunjangan_pendidikan')->insert([
            'pegawai_id' => $this->pegawaiLainId,
            'bulan_label' => 'JULI 2025',
            'gapok' => 3500000,
            'tunjangan_istri' => 0,
            'tunjangan_anak' => 0,
            'potongan_koperasi' => 0,
            'potongan_kas' => 0,
            'created_at' => now(),
        ]);

        Cache::forget('simpeg_dashboard_exec_stats');
        $stats = app(\App\Http\Controllers\DashboardController::class)->getExecutiveStats();

        $this->assertSame(4750000.0, (float) ($stats['payroll_summary']['thr_total'] ?? 0));
        $this->assertSame(4400000.0, (float) ($stats['payroll_summary']['tunj_pendidikan_total'] ?? 0));

        foreach (['payroll', 'thr', 'tunjangan_pendidikan'] as $t) {
            Schema::dropIfExists($t);
        }
    }
}
