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

        Schema::dropIfExists('riwayat_investigasi_pengaduan');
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
            $table->string('catatan_dirut_tahap2')->nullable();
            $table->string('catatan_peninjauan_kembali')->nullable();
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
            $table->text('investigasi_foto')->nullable();
            $table->text('investigasi_video')->nullable();
            $table->text('investigasi_voice')->nullable();
            $table->text('investigasi_dokumen')->nullable();
            $table->string('arsip_pada_tahap')->nullable();
            $table->string('alasan_arsip')->nullable();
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
            $table->timestamps();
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

    public function test_peninjauan_kembali_preserves_all_investigation_rounds_and_routes_to_dirut_tahap3(): void
    {
        /** @var ApiPegawaiController $ctrl */
        $ctrl = app(ApiPegawaiController::class);

        $dispatchUpdate = function (string $role, string $name, string $nik, array $body) use ($ctrl) {
            $req = Request::create('/api/v1/pengaduan/2/status', 'POST', $body);
            $req->attributes->set('auth_user', (object) [
                'id' => '00000000-0000-0000-0000-000000000099',
                'nik' => $nik,
                'name' => $name,
                'role' => $role,
                'userlevel' => '5',
                'divisi_kadiv' => 'teknik',
            ]);
            $res = $ctrl->updateStatusPengaduan($req, 2);
            $json = json_decode($res->getContent(), true);
            $this->assertTrue($json['success'] ?? false, $res->getContent());
            return $json;
        };

        // 1. KSPI memilih eksekutor awal -> TPDPK
        $dispatchUpdate('kspi', 'Ketua SPI', '1711161', [
            'status' => 'investigasiBerjalan',
            'aksi' => 'Memilih eksekutor investigasi: TPDPK',
            'extra' => [
                'eksekutor' => 'tpdpk',
                'petugas_investigasi' => 'Tim TPDPK Satu',
            ],
        ]);

        // 2. Eksekutor kirim investigasi putaran #1 (Tidak Terbukti + bukti awal)
        $dispatchUpdate('tpdpk', 'Tim TPDPK Satu', '1711999', [
            'status' => 'menungguDirutTahap2',
            'aksi' => 'Hasil investigasi dikirim (Tidak Terbukti)',
            'extra' => [
                'kesimpulan_investigasi' => 'tidak_terbukti',
                'hasil_investigasi' => 'Temuan putaran awal: belum ditemukan pelanggaran.',
                'surat_rekomendasi' => 'Rekomendasi awal: pemulihan nama baik.',
                'investigasi_foto' => ['https://example.com/foto-awal.jpg'],
                'investigasi_dokumen' => ['https://example.com/doc-awal.pdf'],
            ],
        ]);

        // 3. Dirut meminta Peninjauan Kembali & kembali ke KSPI
        $dispatchUpdate('direktur', 'Direktur Utama', '1700001', [
            'status' => 'menungguPilihEksekutor',
            'aksi' => 'Meminta peninjauan kembali, dikembalikan ke KSPI',
            'catatan' => 'Periksa ulang saksi lapangan dan BA',
            'extra' => [
                'catatan_peninjauan_kembali' => 'Periksa ulang saksi lapangan dan BA',
            ],
        ]);

        // 4. KSPI menunjuk ulang eksekutor
        $dispatchUpdate('kspi', 'Ketua SPI', '1711161', [
            'status' => 'investigasiBerjalan',
            'aksi' => 'Memilih eksekutor investigasi ulang: TPDPK',
            'extra' => [
                'eksekutor' => 'tpdpk',
                'petugas_investigasi' => 'Tim TPDPK Ulang',
            ],
        ]);

        // 5. Eksekutor kirim hasil peninjauan kembali (Terbukti + bukti baru)
        $resRound2 = $dispatchUpdate('tpdpk', 'Tim TPDPK Ulang', '1711999', [
            'status' => 'menungguDirutTahap2',
            'aksi' => 'Hasil investigasi peninjauan kembali dikirim (Terbukti)',
            'extra' => [
                'kesimpulan_investigasi' => 'terbukti',
                'hasil_investigasi' => 'Temuan PK: pelanggaran terbukti oleh 2 saksi.',
                'surat_rekomendasi' => 'Rekomendasi PK: Sanksi teguran tertulis.',
                'investigasi_foto' => ['https://example.com/foto-pk.jpg'],
                'investigasi_dokumen' => ['https://example.com/doc-pk.pdf'],
            ],
        ]);

        // Harus masuk status Approval Tahap 3 Dirut
        $this->assertSame('menungguDirutTahap3', $resRound2['data']['status'] ?? null);

        // Fetch API pengaduan untuk direktur dan verifikasi kedua putaran + bukti tersimpan lengkap
        $req = Request::create('/api/v1/pengaduan', 'GET', ['scope' => 'role']);
        $req->attributes->set('auth_user', (object) [
            'id' => '00000000-0000-0000-0000-000000000001',
            'nik' => '1700001',
            'name' => 'Direktur Utama',
            'role' => 'direktur',
            'userlevel' => '5',
        ]);
        $payload = json_decode($ctrl->pengaduan($req)->getContent(), true);
        $row2 = collect($payload['data'] ?? [])->firstWhere('id', 2);

        $this->assertNotNull($row2);
        $this->assertSame('menungguDirutTahap3', $row2['status']);
        $this->assertCount(2, $row2['riwayat_investigasi'] ?? []);

        $round1 = $row2['riwayat_investigasi'][0];
        $round2 = $row2['riwayat_investigasi'][1];
        $this->assertSame('tidak_terbukti', $round1['kesimpulan_investigasi']);
        $this->assertSame(['https://example.com/foto-awal.jpg'], $round1['investigasi_foto']);
        $this->assertSame(['https://example.com/doc-awal.pdf'], $round1['investigasi_dokumen']);

        $this->assertSame('terbukti', $round2['kesimpulan_investigasi']);
        $this->assertSame('peninjauan_kembali', $round2['jenis_tahap']);
        $this->assertSame('Periksa ulang saksi lapangan dan BA', $round2['catatan_peninjauan_kembali']);
        $this->assertSame(['https://example.com/foto-pk.jpg'], $round2['investigasi_foto']);
        $this->assertSame(['https://example.com/doc-pk.pdf'], $round2['investigasi_dokumen']);

        // Pastikan riwayat status mencatat ringkasan lengkap putaran 1 & 2
        $statusNotes = collect($row2['riwayat_status'] ?? [])
            ->pluck('keterangan')
            ->filter()
            ->implode("\n");
        $this->assertStringContainsString('Temuan putaran awal', $statusNotes);
        $this->assertStringContainsString('Temuan PK', $statusNotes);
        $this->assertStringContainsString('Periksa ulang saksi lapangan dan BA', $statusNotes);

        // 6. Dirut Approve di Tahap 3 -> menungguSdm
        $resTahap3 = $dispatchUpdate('direktur', 'Direktur Utama', '1700001', [
            'status' => 'menungguSdm',
            'aksi' => '[Approval Tahap 3] Menerima hasil investigasi: TERBUKTI',
            'catatan' => 'Setuju diteruskan ke SDM',
            'extra' => [
                'keputusan_dirut_tahap2' => 'terima',
                'catatan_dirut_tahap2' => 'Setuju diteruskan ke SDM',
            ],
        ]);
        $this->assertSame('menungguSdm', $resTahap3['data']['status'] ?? null);
    }
}
