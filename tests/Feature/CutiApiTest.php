<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ApiPegawaiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CutiApiTest extends TestCase
{
    private object $pegawai;
    private object $pegawaiLain;
    private object $sdm;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        Schema::dropIfExists('notifikasi');
        Schema::dropIfExists('tbl_ttd');
        Schema::dropIfExists('pengajuan_cuti');
        Schema::dropIfExists('pegawai');

        Schema::create('pegawai', function ($table) {
            $table->string('id')->primary();
            $table->string('nik')->unique();
            $table->string('name');
            $table->string('gelar')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('unit_kerja')->nullable();
            $table->string('golongan')->nullable();
            $table->string('alamat')->nullable();
            $table->string('no_telp')->nullable();
            $table->string('role')->default('pegawai');
            $table->string('userlevel')->default('5');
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

        Schema::create('notifikasi', function ($table) {
            $table->increments('id');
            $table->string('untuk_pegawai_id');
            $table->string('judul');
            $table->text('pesan');
            $table->boolean('dibaca')->default(false);
            $table->timestamp('waktu')->nullable();
            $table->timestamps();
        });

        Schema::create('tbl_ttd', function ($table) {
            $table->increments('id');
            $table->string('kode')->unique();
            $table->string('judul')->nullable();
            $table->string('kota')->nullable();
            $table->string('label1')->nullable();
            $table->string('jabatan1')->nullable();
            $table->string('nama1')->nullable();
            $table->string('nik1')->nullable();
            $table->string('label2')->nullable();
            $table->string('jabatan2')->nullable();
            $table->string('nama2')->nullable();
            $table->string('nik2')->nullable();
            $table->string('label3')->nullable();
            $table->string('jabatan3')->nullable();
            $table->string('nama3')->nullable();
            $table->string('nik3')->nullable();
        });

        DB::table('pegawai')->insert([
            [
                'id' => 'uuid-peg-1',
                'nik' => '1711256',
                'name' => 'Aam Hamdan',
                'gelar' => 'S.H.',
                'jabatan' => 'Manajer Unit Pelayanan Arahan',
                'unit_kerja' => 'Cabang Arahan',
                'golongan' => 'C.4',
                'alamat' => 'Jl. Raya Arahan No. 10, Indramayu',
                'no_telp' => '081234567890',
                'role' => 'pegawai',
                'userlevel' => '5',
            ],
            [
                'id' => 'uuid-peg-2',
                'nik' => '1711002',
                'name' => 'Budi Santoso',
                'gelar' => 'S.T.',
                'jabatan' => 'Staf Distribusi',
                'unit_kerja' => 'Distribusi',
                'golongan' => 'C.1',
                'alamat' => 'Indramayu',
                'no_telp' => '081299998888',
                'role' => 'pegawai',
                'userlevel' => '5',
            ],
            [
                'id' => 'uuid-sdm-1',
                'nik' => '1711254',
                'name' => 'Heddy Kelana, S.H.',
                'gelar' => null,
                'jabatan' => 'Manajer SDM',
                'unit_kerja' => 'Bagian SDM',
                'golongan' => 'D.2',
                'alamat' => 'Indramayu',
                'no_telp' => '081100011122',
                'role' => 'sdm',
                'userlevel' => '1',
            ],
        ]);

        DB::table('tbl_ttd')->insert([
            'kode' => 'gaji',
            'judul' => 'Penggajian & SDM',
            'kota' => 'Indramayu',
            'label3' => 'MENGETAHUI / MENGESAHKAN,',
            'jabatan3' => 'Manajer Bidang SDM',
            'nama3' => 'HEDDY KELANA, S.H.',
            'nik3' => '17 11 100',
        ]);

        $this->pegawai = DB::table('pegawai')->where('nik', '1711256')->first();
        $this->pegawaiLain = DB::table('pegawai')->where('nik', '1711002')->first();
        $this->sdm = DB::table('pegawai')->where('nik', '1711254')->first();
    }

    private function makeRequest(string $method, string $uri, object $authUser, array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->attributes->set('auth_user', $authUser);
        return $request;
    }

    public function test_pegawai_can_submit_cuti_and_blocks_idor(): void
    {
        $controller = new ApiPegawaiController();

        $req = $this->makeRequest('POST', '/api/v1/cuti', $this->pegawai, [
            'jenis' => 'Cuti Tahunan',
            'tanggal_mulai' => '2026-11-10',
            'tanggal_selesai' => '2026-11-12',
            'alasan' => 'Acara keluarga di luar kota',
            'alamat_cuti' => 'Jl. Sudirman No. 5, Bandung',
            'no_telp' => '081200001111',
        ]);

        $res = $controller->storeCuti($req);
        $this->assertSame(200, $res->getStatusCode());
        $payload = json_decode($res->getContent(), true);
        $this->assertTrue($payload['success']);
        $this->assertSame('PENDING', $payload['data']['status']);
        $this->assertSame(3, $payload['data']['durasi_hari']);
        $this->assertSame('Cuti Tahunan', $payload['data']['jenis']);
        $this->assertStringStartsWith('850/001/SDM/', $payload['data']['no_surat']);

        // Regular employee cannot submit cuti for another employee
        $idorReq = $this->makeRequest('POST', '/api/v1/cuti', $this->pegawai, [
            'nik' => $this->pegawaiLain->nik,
            'jenis' => 'Cuti Sakit',
            'tanggal_mulai' => '2026-11-15',
            'tanggal_selesai' => '2026-11-15',
            'alasan' => 'Demam',
        ]);
        $idorRes = $controller->storeCuti($idorReq);
        $this->assertSame(403, $idorRes->getStatusCode());
    }

    public function test_sdm_approval_updates_quota_notification_and_surat_access(): void
    {
        $controller = new ApiPegawaiController();

        // Seed 2 requests: 1 by pegawai (3 days Cuti Tahunan), 1 by pegawaiLain (1 day Cuti Sakit)
        $r1 = json_decode($controller->storeCuti($this->makeRequest('POST', '/api/v1/cuti', $this->pegawai, [
            'jenis' => 'Cuti Tahunan',
            'tanggal_mulai' => '2026-11-10',
            'tanggal_selesai' => '2026-11-12',
            'alasan' => 'Liburan tahunan keluarga',
        ]))->getContent(), true);
        $cutiId1 = $r1['data']['id'];

        $r2 = json_decode($controller->storeCuti($this->makeRequest('POST', '/api/v1/cuti', $this->pegawaiLain, [
            'jenis' => 'Cuti Sakit',
            'tanggal_mulai' => '2026-11-14',
            'tanggal_selesai' => '2026-11-14',
            'alasan' => 'Periksa dokter',
        ]))->getContent(), true);
        $cutiId2 = $r2['data']['id'];

        // Regular employee asking all=1 still gets ONLY their own rows
        $selfAllRes = json_decode($controller->getCuti(
            $this->makeRequest('GET', '/api/v1/cuti', $this->pegawai, ['all' => '1', 'tahun' => '2026'])
        )->getContent(), true);
        $this->assertCount(1, $selfAllRes['data']);
        $this->assertSame($cutiId1, $selfAllRes['data'][0]['id']);

        // SDM asking all=1 sees both
        $sdmAllRes = json_decode($controller->getCuti(
            $this->makeRequest('GET', '/api/v1/cuti', $this->sdm, ['all' => '1', 'tahun' => '2026'])
        )->getContent(), true);
        $this->assertCount(2, $sdmAllRes['data']);

        // SDM approves #1 with note
        $approveRes = $controller->updateCutiStatus(
            $this->makeRequest('PUT', "/api/v1/cuti/{$cutiId1}/status", $this->sdm, [
                'status' => 'DISETUJUI',
                'catatan_approver' => 'Disetujui sesuai hak cuti tahunan.',
            ]),
            $cutiId1
        );
        $this->assertSame(200, $approveRes->getStatusCode());
        $approvedPayload = json_decode($approveRes->getContent(), true);
        $this->assertSame('DISETUJUI', $approvedPayload['data']['status']);
        $this->assertSame('Heddy Kelana, S.H.', $approvedPayload['data']['diputuskan_oleh']);
        $this->assertSame('Disetujui sesuai hak cuti tahunan.', $approvedPayload['data']['catatan_approver']);

        // Notification row recorded in DB
        $notifCount = DB::table('notifikasi')->where('untuk_pegawai_id', $this->pegawai->id)->count();
        $this->assertSame(1, $notifCount);

        // Employee quota summary reflects 3 used days -> 9 remaining
        $personalAfter = json_decode($controller->getCuti(
            $this->makeRequest('GET', '/api/v1/cuti', $this->pegawai, ['tahun' => '2026', 'status' => 'DISETUJUI'])
        )->getContent(), true);
        $this->assertCount(1, $personalAfter['data']);
        $this->assertSame(12, $personalAfter['meta']['summary']['kuota_tahunan']);
        $this->assertSame(3, $personalAfter['meta']['summary']['cuti_tahunan_terpakai']);
        $this->assertSame(9, $personalAfter['meta']['summary']['sisa_cuti_tahunan']);

        // Surat endpoint works for owner & SDM, blocked for unrelated employee
        $suratOwner = $controller->getCutiSurat(
            $this->makeRequest('GET', "/api/v1/cuti/{$cutiId1}/surat", $this->pegawai),
            $cutiId1
        );
        $this->assertSame(200, $suratOwner->getStatusCode());
        $suratJson = json_decode($suratOwner->getContent(), true);
        $this->assertSame('HEDDY KELANA, S.H.', $suratJson['data']['pejabat_ttd']['pembuat']['nama']);

        $suratBlocked = $controller->getCutiSurat(
            $this->makeRequest('GET', "/api/v1/cuti/{$cutiId2}/surat", $this->pegawai),
            $cutiId2
        );
        $this->assertSame(403, $suratBlocked->getStatusCode());
    }
}
