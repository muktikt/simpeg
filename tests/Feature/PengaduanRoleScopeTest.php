<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ApiPegawaiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PengaduanRoleScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('riwayat_status_pengaduan');
        Schema::dropIfExists('pengaduan_pegawai');

        Schema::create('pengaduan_pegawai', function ($table) {
            $table->increments('id');
            $table->string('nomor_pengaduan')->nullable();
            $table->string('pelapor_id')->nullable();
            $table->string('nik')->nullable();
            $table->string('nama_pegawai')->nullable();
            $table->string('kategori')->nullable();
            $table->string('judul')->nullable();
            $table->text('deskripsi')->nullable();
            $table->string('status')->default('menungguKadiv');
            $table->string('keputusan_kadiv')->nullable();
            $table->string('keputusan_dirut_tahap1')->nullable();
            $table->string('keputusan_dirut_tahap2')->nullable();
            $table->string('eksekutor')->nullable();
            $table->string('executor_id')->nullable();
            $table->string('eksekutor_divisi_kadiv')->nullable();
            $table->string('eksekutor_tindak_lanjut')->nullable();
            $table->string('eksekutor_tindak_lanjut_divisi_kadiv')->nullable();
            $table->string('petugas_investigasi')->nullable();
            $table->string('kesimpulan_investigasi')->nullable();
            $table->string('arsip_pada_tahap')->nullable();
            $table->string('nomor_surat_putusan')->nullable();
            $table->string('file_surat_putusan')->nullable();
            $table->text('foto_bukti')->nullable();
            $table->text('dokumen_pendukung')->nullable();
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
        });

        $now = now();
        DB::table('pengaduan_pegawai')->insert([
            [
                'id' => 1,
                'nomor_pengaduan' => 'PGD-001',
                'kategori' => 'Pelanggaran Teknik',
                'judul' => 'Menunggu Dirut Tahap 1',
                'status' => 'menungguDirutTahap1',
                'keputusan_kadiv' => 'terima',
                'keputusan_dirut_tahap1' => null,
                'eksekutor' => null,
                'eksekutor_divisi_kadiv' => null,
                'kesimpulan_investigasi' => null,
                'arsip_pada_tahap' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'nomor_pengaduan' => 'PGD-002',
                'kategori' => 'Pelanggaran Teknik',
                'judul' => 'Sudah Disetujui Dirut Tahap 1 -> Pilih Eksekutor',
                'status' => 'menungguPilihEksekutor',
                'keputusan_kadiv' => 'terima',
                'keputusan_dirut_tahap1' => 'terima',
                'eksekutor' => null,
                'eksekutor_divisi_kadiv' => null,
                'kesimpulan_investigasi' => null,
                'arsip_pada_tahap' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 3,
                'nomor_pengaduan' => 'PGD-003',
                'kategori' => 'Pelanggaran Administrasi',
                'judul' => 'Lintas Divisi Dieksekusi Kadiv Teknik Selesai',
                'status' => 'selesai',
                'keputusan_kadiv' => 'terima',
                'keputusan_dirut_tahap1' => 'terima',
                'eksekutor' => 'kadiv',
                'eksekutor_divisi_kadiv' => 'teknik',
                'kesimpulan_investigasi' => 'Terbukti',
                'arsip_pada_tahap' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 4,
                'nomor_pengaduan' => 'PGD-004',
                'kategori' => 'Pelanggaran Administrasi',
                'judul' => 'Diinvestigasi TPDPK -> Menunggu SDM',
                'status' => 'menungguSdm',
                'keputusan_kadiv' => 'terima',
                'keputusan_dirut_tahap1' => 'terima',
                'eksekutor' => 'tpdpk',
                'eksekutor_divisi_kadiv' => null,
                'kesimpulan_investigasi' => 'Terbukti',
                'arsip_pada_tahap' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 5,
                'nomor_pengaduan' => 'PGD-005',
                'kategori' => 'Pelanggaran Administrasi',
                'judul' => 'Baru Masuk Kadiv Admin',
                'status' => 'menungguKadiv',
                'keputusan_kadiv' => null,
                'keputusan_dirut_tahap1' => null,
                'eksekutor' => null,
                'eksekutor_divisi_kadiv' => null,
                'kesimpulan_investigasi' => null,
                'arsip_pada_tahap' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    private function fetchForRole(string $role, ?string $divisiKadiv = null, string $nik = '1000'): array
    {
        $req = Request::create('/api/v1/pengaduan', 'GET', ['scope' => 'role']);
        $user = (object) [
            'id' => '00000000-0000-0000-0000-000000000001',
            'nik' => $nik,
            'name' => 'Test User',
            'role' => $role,
            'userlevel' => $role === 'sdm' ? '1' : '5',
            'divisi_kadiv' => $divisiKadiv,
        ];
        $req->attributes->set('auth_user', $user);

        /** @var ApiPegawaiController $ctrl */
        $ctrl = app(ApiPegawaiController::class);
        $res = $ctrl->pengaduan($req);
        $payload = json_decode($res->getContent(), true);
        $this->assertTrue($payload['success'] ?? false);
        return collect($payload['data'] ?? [])->pluck('id')->all();
    }

    public function test_dirut_receives_pending_and_stage1_approved_menunggu_pilih_eksekutor(): void
    {
        $dirutIds = $this->fetchForRole('direktur');
        $this->assertContains(1, $dirutIds);
        $this->assertContains(2, $dirutIds); // Disetujui Tahap 1 -> harus tetap dikembalikan ke Dirut!
        $this->assertContains(3, $dirutIds);
        $this->assertContains(4, $dirutIds);
        $this->assertNotContains(5, $dirutIds); // Baru di Kadiv, belum masuk Dirut
    }

    public function test_kspi_tpdpk_kadiv_and_sdm_receive_complete_lifecycle_items(): void
    {
        $kspiIds = $this->fetchForRole('kspi');
        $this->assertContains(1, $kspiIds);
        $this->assertContains(2, $kspiIds);
        $this->assertContains(4, $kspiIds); // menungguSdm juga tetap terlihat di KSPI

        $kadivTeknikIds = $this->fetchForRole('kadiv', 'teknik', '1711251');
        $this->assertContains(3, $kadivTeknikIds); // kasus kategori admin tapi dieksekusi Kadiv Teknik & selesai
        $this->assertNotContains(5, $kadivTeknikIds); // kategori admin baru masuk tidak bocor ke Teknik

        $tpdpkIds = $this->fetchForRole('tpdpk', null, '1711161');
        $this->assertContains(4, $tpdpkIds); // kasus TPDPK tetap muncul meski sudah menungguSdm

        $sdmIds = $this->fetchForRole('sdm');
        $this->assertContains(3, $sdmIds);
        $this->assertContains(4, $sdmIds);
        $this->assertNotContains(1, $sdmIds);
    }
}
