<?php

namespace Tests\Feature;

use App\Http\Controllers\AbsensiController;
use App\Http\Controllers\Api\ApiPegawaiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AbsensiApiTest extends TestCase
{
    private object $pegawai;
    private object $pegawaiLain;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Cache::forever('simpeg_hari_kerja', 25);

        Schema::dropIfExists('absensi_harian');
        Schema::dropIfExists('prestasi');
        Schema::dropIfExists('attendance');
        Schema::dropIfExists('pegawai');

        Schema::create('pegawai', function ($table) {
            $table->increments('id');
            $table->string('nik')->unique();
            $table->string('name');
            $table->string('jabatan')->nullable();
            $table->string('unit_kerja')->nullable();
            $table->string('role')->default('pegawai');
            $table->string('userlevel')->default('5');
        });

        Schema::create('attendance', function ($table) {
            $table->increments('id');
            $table->integer('pegawai_id');
            $table->integer('tahun');
            $table->integer('bulan');
            $table->text('bulan_label')->nullable();
            $table->integer('hadir')->default(0);
            $table->integer('telat')->default(0);
            $table->integer('izin')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('prestasi', function ($table) {
            $table->increments('id');
            $table->integer('pegawai_id');
            $table->string('tanggal')->nullable();
            $table->text('keterangan')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('absensi_harian', function ($table) {
            $table->increments('id');
            $table->integer('pegawai_id');
            $table->string('tanggal');
            $table->string('jam_masuk')->nullable();
            $table->string('jam_pulang')->nullable();
            $table->string('status')->default('hadir');
            $table->text('keterangan')->nullable();
            $table->string('foto_url')->nullable();
            $table->double('lat')->nullable();
            $table->double('lng')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        DB::table('pegawai')->insert([
            [
                'id' => 101,
                'nik' => '1711179',
                'name' => 'Nandang Mulyana',
                'jabatan' => 'Manajer Cabang',
                'unit_kerja' => 'Cabang Kedokan Bunder',
                'role' => 'pegawai',
                'userlevel' => '5',
            ],
            [
                'id' => 102,
                'nik' => '1711999',
                'name' => 'Pegawai Lain',
                'jabatan' => 'Staf',
                'unit_kerja' => 'Kantor Pusat',
                'role' => 'pegawai',
                'userlevel' => '5',
            ],
        ]);

        $this->pegawai = DB::table('pegawai')->where('id', 101)->first();
        $this->pegawaiLain = DB::table('pegawai')->where('id', 102)->first();
    }

    private function makeRequest(string $method, string $uri, object $authUser, array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->attributes->set('auth_user', $authUser);

        return $request;
    }

    public function test_absensi_prioritizes_latest_web_attendance_period_with_buckets_and_prestasi_izin(): void
    {
        DB::table('attendance')->insert([
            [
                'pegawai_id' => 101,
                'tahun' => 2026,
                'bulan' => 7,
                'bulan_label' => AbsensiController::encodeBulanLabelMeta(7, 2026, [
                    'tgl_rekap_absen' => '2026-07-01',
                    'telat_a' => 1,
                    'telat_b' => 0,
                    'telat_c' => 0,
                    'telat_d' => 0,
                    'pulang_cepat' => 0,
                    'no_in_out' => 0,
                    'apel_hari_besar' => 0,
                ]),
                'hadir' => 25,
                'telat' => 1,
                'izin' => 0,
                'created_at' => '2026-07-31 10:00:00',
            ],
            [
                'pegawai_id' => 101,
                'tahun' => 2026,
                'bulan' => 11,
                'bulan_label' => AbsensiController::encodeBulanLabelMeta(11, 2026, [
                    'tgl_rekap_absen' => '2026-11-01',
                    'telat_a' => 2,
                    'telat_b' => 1,
                    'telat_c' => 0,
                    'telat_d' => 1,
                    'pulang_cepat' => 0,
                    'no_in_out' => 1,
                    'apel_hari_besar' => 1,
                ]),
                'hadir' => 24,
                'telat' => 5,
                'izin' => 0,
                'created_at' => '2026-11-30 10:00:00',
            ],
        ]);

        DB::table('prestasi')->insert([
            'pegawai_id' => 101,
            'tanggal' => '2026-11-01',
            'keterangan' => json_encode([
                'izin_ket' => 1,
                'izin_non_ket' => 0,
                'sakit_ket' => 1,
                'sakit_non_ket' => 0,
                'alpha' => 0,
                'cuti' => 0,
                'dinas_luar' => 2,
            ]),
            'created_at' => '2026-11-30 10:05:00',
        ]);

        $controller = new ApiPegawaiController();
        $res = $controller->absensi($this->makeRequest('GET', '/api/v1/absensi', $this->pegawai));

        $this->assertSame(200, $res->getStatusCode());
        $payload = json_decode($res->getContent(), true);

        $this->assertTrue($payload['success']);
        $this->assertSame('November 2026', $payload['summary']['bulan_label']);
        $this->assertSame('attendance', $payload['summary']['sumber']);
        $this->assertSame(25, $payload['summary']['hari_kerja']);
        $this->assertSame(24, $payload['summary']['hadir']);
        $this->assertSame(5, $payload['summary']['telat']);
        $this->assertSame(2, $payload['summary']['izin']);
        $this->assertTrue($payload['summary']['has_data']);

        $this->assertCount(2, $payload['rekap_bulanan']);
        $this->assertSame('November 2026', $payload['rekap_bulanan'][0]['bulan_label']);
        $this->assertSame('Juli 2026', $payload['rekap_bulanan'][1]['bulan_label']);
        $this->assertSame(2, $payload['rekap_bulanan'][0]['telat_a']);
        $this->assertSame(1, $payload['rekap_bulanan'][0]['telat_b']);
        $this->assertSame(1, $payload['rekap_bulanan'][0]['telat_d']);
        $this->assertSame(1, $payload['rekap_bulanan'][0]['no_in_out']);
        $this->assertSame(1, $payload['rekap_bulanan'][0]['apel_hari_besar']);
        $this->assertSame(2, $payload['rekap_bulanan'][0]['dinas_luar']);
    }

    public function test_absensi_falls_back_to_absensi_harian_case_insensitively_and_handles_empty(): void
    {
        $controller = new ApiPegawaiController();

        $emptyRes = $controller->absensi($this->makeRequest('GET', '/api/v1/absensi', $this->pegawai));
        $emptyPayload = json_decode($emptyRes->getContent(), true);
        $this->assertFalse($emptyPayload['summary']['has_data']);
        $this->assertSame(0, $emptyPayload['summary']['hadir']);
        $this->assertSame([], $emptyPayload['rekap_bulanan']);

        DB::table('absensi_harian')->insert([
            [
                'pegawai_id' => 101,
                'tanggal' => '2026-12-01',
                'jam_masuk' => '2026-12-01 07:25:00',
                'status' => 'hadir',
            ],
            [
                'pegawai_id' => 101,
                'tanggal' => '2026-12-02',
                'jam_masuk' => '2026-12-02 08:15:00',
                'status' => 'telat',
            ],
            [
                'pegawai_id' => 101,
                'tanggal' => '2026-12-03',
                'jam_masuk' => null,
                'status' => 'izin',
            ],
        ]);

        $dailyRes = $controller->absensi($this->makeRequest('GET', '/api/v1/absensi', $this->pegawai));
        $dailyPayload = json_decode($dailyRes->getContent(), true);
        $this->assertSame('absensi_harian', $dailyPayload['summary']['sumber']);
        $this->assertSame('Desember 2026', $dailyPayload['summary']['bulan_label']);
        $this->assertSame(1, $dailyPayload['summary']['hadir']);
        $this->assertSame(1, $dailyPayload['summary']['telat']);
        $this->assertSame(1, $dailyPayload['summary']['izin']);
    }

    public function test_absensi_blocks_idor_when_pegawai_requests_other_nik(): void
    {
        $controller = new ApiPegawaiController();
        $res = $controller->absensi($this->makeRequest('GET', '/api/v1/absensi', $this->pegawai, [
            'nik' => $this->pegawaiLain->nik,
        ]));

        $this->assertSame(403, $res->getStatusCode());
    }
}
