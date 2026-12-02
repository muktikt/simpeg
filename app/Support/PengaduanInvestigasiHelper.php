<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PengaduanInvestigasiHelper
{
    public static function ensureTable(): void
    {
        try {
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
        } catch (\Throwable $e) {
            Log::warning('ensureTable riwayat_investigasi_pengaduan failed: ' . $e->getMessage());
        }
    }

    public static function hasPeninjauanKembali(int $pengaduanId, ?object $pengaduan = null): bool
    {
        if ($pengaduan && ! empty(trim((string) ($pengaduan->catatan_peninjauan_kembali ?? '')))) {
            return true;
        }
        if ($pengaduan && ($pengaduan->status ?? '') === 'peninjauanKembali') {
            return true;
        }

        try {
            $rows = DB::table('riwayat_status_pengaduan')
                ->where('pengaduan_id', $pengaduanId)
                ->get(['status', 'status_lama', 'aksi']);

            foreach ($rows as $r) {
                $aksiLow = strtolower((string) ($r->aksi ?? ''));
                if (
                    ($r->status ?? '') === 'peninjauanKembali'
                    || ($r->status_lama ?? '') === 'menungguDirutTahap2' && ($r->status ?? '') === 'menungguPilihEksekutor'
                    || str_contains($aksiLow, 'peninjauan kembali')
                    || str_contains($aksiLow, 'tinjau ulang')
                ) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return false;
    }

    /**
     * Snapshot existing investigation columns on `pengaduan_pegawai` into
     * `riwayat_investigasi_pengaduan` as Tahap #1 if no history row exists yet,
     * so re-investigation or Peninjauan Kembali never erases earlier findings/evidence.
     */
    public static function snapshotExistingBeforeOverwrite(?object $pengaduan): void
    {
        if (! $pengaduan || empty($pengaduan->id)) {
            return;
        }

        $hasData = ! empty(trim((string) ($pengaduan->hasil_investigasi ?? '')))
            || ! empty(trim((string) ($pengaduan->kesimpulan_investigasi ?? '')))
            || ! empty(trim((string) ($pengaduan->surat_rekomendasi ?? '')));
        if (! $hasData) {
            return;
        }

        self::ensureTable();

        $alreadyCount = DB::table('riwayat_investigasi_pengaduan')
            ->where('pengaduan_id', $pengaduan->id)
            ->count();

        if ($alreadyCount > 0) {
            return;
        }

        $executorSubmitRow = DB::table('riwayat_status_pengaduan')
            ->where('pengaduan_id', $pengaduan->id)
            ->where(function ($q) {
                $q->where('aksi', 'ilike', '%hasil investigasi%')
                    ->orWhere('aksi', 'ilike', '%menyelesaikan investigasi%')
                    ->orWhere('status_lama', 'investigasiBerjalan')
                    ->orWhere('status_lama', 'revisiInvestigasi');
            })
            ->orderByDesc('id')
            ->first();

        $now = now();
        DB::table('riwayat_investigasi_pengaduan')->insert([
            'pengaduan_id' => $pengaduan->id,
            'tahap_ke' => 1,
            'jenis_tahap' => 'investigasi_awal',
            'eksekutor' => $pengaduan->eksekutor ?? null,
            'eksekutor_divisi_kadiv' => $pengaduan->eksekutor_divisi_kadiv ?? null,
            'petugas_investigasi' => $pengaduan->petugas_investigasi ?? null,
            'oleh' => $executorSubmitRow->oleh ?? ($pengaduan->petugas_investigasi ?? 'Tim Investigator'),
            'role' => $executorSubmitRow->role ?? ($pengaduan->eksekutor ?? 'tpdpk'),
            'kesimpulan_investigasi' => $pengaduan->kesimpulan_investigasi ?? null,
            'hasil_investigasi' => $pengaduan->hasil_investigasi ?? null,
            'surat_rekomendasi' => $pengaduan->surat_rekomendasi ?? null,
            'catatan_peninjauan_kembali' => null,
            'investigasi_foto' => is_string($pengaduan->investigasi_foto ?? null)
                ? $pengaduan->investigasi_foto
                : PgArrayHelper::encode(PgArrayHelper::parse($pengaduan->investigasi_foto ?? null)),
            'investigasi_dokumen' => is_string($pengaduan->investigasi_dokumen ?? null)
                ? $pengaduan->investigasi_dokumen
                : PgArrayHelper::encode(PgArrayHelper::parse($pengaduan->investigasi_dokumen ?? null)),
            'investigasi_video' => is_string($pengaduan->investigasi_video ?? null)
                ? $pengaduan->investigasi_video
                : PgArrayHelper::encode(PgArrayHelper::parse($pengaduan->investigasi_video ?? null)),
            'investigasi_voice' => is_string($pengaduan->investigasi_voice ?? null)
                ? $pengaduan->investigasi_voice
                : PgArrayHelper::encode(PgArrayHelper::parse($pengaduan->investigasi_voice ?? null)),
            'tanggal' => $pengaduan->tanggal_hasil_investigasi ?? ($executorSubmitRow->tanggal ?? ($pengaduan->updated_at ?? $now)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Record a new investigation submission round into `riwayat_investigasi_pengaduan`.
     */
    public static function recordRound(
        int $pengaduanId,
        ?object $pengaduanBefore,
        array $payload
    ): array {
        self::ensureTable();
        self::snapshotExistingBeforeOverwrite($pengaduanBefore);

        $maxRound = (int) (DB::table('riwayat_investigasi_pengaduan')
            ->where('pengaduan_id', $pengaduanId)
            ->max('tahap_ke') ?? 0);
        $nextRound = $maxRound + 1;

        $isPk = self::hasPeninjauanKembali($pengaduanId, $pengaduanBefore);
        $statusLama = (string) ($pengaduanBefore->status ?? '');
        $jenisTahap = $nextRound === 1
            ? 'investigasi_awal'
            : ($statusLama === 'revisiInvestigasi' ? 'revisi' : ($isPk ? 'peninjauan_kembali' : 'investigasi_lanjutan'));

        $now = $payload['tanggal'] ?? now();

        $fotoEnc = is_string($payload['investigasi_foto'] ?? null)
            ? $payload['investigasi_foto']
            : PgArrayHelper::encode(PgArrayHelper::parse($payload['investigasi_foto'] ?? []));
        $dokEnc = is_string($payload['investigasi_dokumen'] ?? null)
            ? $payload['investigasi_dokumen']
            : PgArrayHelper::encode(PgArrayHelper::parse($payload['investigasi_dokumen'] ?? []));
        $vidEnc = is_string($payload['investigasi_video'] ?? null)
            ? $payload['investigasi_video']
            : PgArrayHelper::encode(PgArrayHelper::parse($payload['investigasi_video'] ?? []));
        $vocEnc = is_string($payload['investigasi_voice'] ?? null)
            ? $payload['investigasi_voice']
            : PgArrayHelper::encode(PgArrayHelper::parse($payload['investigasi_voice'] ?? []));

        $row = [
            'pengaduan_id' => $pengaduanId,
            'tahap_ke' => $nextRound,
            'jenis_tahap' => $jenisTahap,
            'eksekutor' => $payload['eksekutor'] ?? ($pengaduanBefore->eksekutor ?? null),
            'eksekutor_divisi_kadiv' => $payload['eksekutor_divisi_kadiv'] ?? ($pengaduanBefore->eksekutor_divisi_kadiv ?? null),
            'petugas_investigasi' => $payload['petugas_investigasi'] ?? ($pengaduanBefore->petugas_investigasi ?? null),
            'oleh' => $payload['oleh'] ?? 'Tim Investigator',
            'role' => $payload['role'] ?? 'tpdpk',
            'kesimpulan_investigasi' => $payload['kesimpulan_investigasi'] ?? null,
            'hasil_investigasi' => $payload['hasil_investigasi'] ?? null,
            'surat_rekomendasi' => $payload['surat_rekomendasi'] ?? null,
            'catatan_peninjauan_kembali' => $isPk ? ($pengaduanBefore->catatan_peninjauan_kembali ?? null) : null,
            'investigasi_foto' => $fotoEnc,
            'investigasi_dokumen' => $dokEnc,
            'investigasi_video' => $vidEnc,
            'investigasi_voice' => $vocEnc,
            'tanggal' => $now,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $row['id'] = DB::table('riwayat_investigasi_pengaduan')->insertGetId($row);
        return $row;
    }

    /**
     * Fetch normalized investigation history grouped by pengaduan_id.
     */
    public static function getHistoryMapForRows(array $rows): array
    {
        self::ensureTable();
        $ids = collect($rows)->pluck('id')->filter()->values()->all();
        if (empty($ids)) {
            return [];
        }

        $grouped = [];
        try {
            $historyRows = DB::table('riwayat_investigasi_pengaduan')
                ->whereIn('pengaduan_id', $ids)
                ->orderBy('tahap_ke', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            foreach ($historyRows as $hr) {
                $grouped[$hr->pengaduan_id][] = self::formatRow($hr);
            }
        } catch (\Throwable $e) {
            $grouped = [];
        }

        // Backfill on-the-fly for existing rows that don't yet have riwayat_investigasi_pengaduan
        foreach ($rows as $r) {
            $obj = is_object($r) ? $r : (object) $r;
            $pid = $obj->id ?? null;
            if (! $pid || ! empty($grouped[$pid])) {
                continue;
            }
            $hasLegacy = ! empty(trim((string) ($obj->hasil_investigasi ?? '')))
                || ! empty(trim((string) ($obj->kesimpulan_investigasi ?? '')))
                || ! empty(trim((string) ($obj->surat_rekomendasi ?? '')));
            if ($hasLegacy) {
                $grouped[$pid] = [self::formatRow((object) [
                    'id' => 0,
                    'pengaduan_id' => $pid,
                    'tahap_ke' => 1,
                    'jenis_tahap' => self::hasPeninjauanKembali((int) $pid, $obj) ? 'peninjauan_kembali' : 'investigasi_awal',
                    'eksekutor' => $obj->eksekutor ?? null,
                    'eksekutor_divisi_kadiv' => $obj->eksekutor_divisi_kadiv ?? null,
                    'petugas_investigasi' => $obj->petugas_investigasi ?? null,
                    'oleh' => $obj->petugas_investigasi ?? 'Tim Investigator',
                    'role' => $obj->eksekutor ?? 'tpdpk',
                    'kesimpulan_investigasi' => $obj->kesimpulan_investigasi ?? null,
                    'hasil_investigasi' => $obj->hasil_investigasi ?? null,
                    'surat_rekomendasi' => $obj->surat_rekomendasi ?? null,
                    'catatan_peninjauan_kembali' => $obj->catatan_peninjauan_kembali ?? null,
                    'investigasi_foto' => $obj->investigasi_foto ?? '[]',
                    'investigasi_dokumen' => $obj->investigasi_dokumen ?? '[]',
                    'investigasi_video' => $obj->investigasi_video ?? '[]',
                    'investigasi_voice' => $obj->investigasi_voice ?? '[]',
                    'tanggal' => $obj->tanggal_hasil_investigasi ?? ($obj->updated_at ?? null),
                ])];
            }
        }

        return $grouped;
    }

    public static function getHistory(int $pengaduanId, ?object $pengaduan = null): array
    {
        if (! $pengaduan) {
            $pengaduan = DB::table('pengaduan_pegawai')->where('id', $pengaduanId)->first();
        }
        if (! $pengaduan) {
            return [];
        }
        $map = self::getHistoryMapForRows([$pengaduan]);
        return $map[$pengaduanId] ?? [];
    }

    public static function formatRow(object $hr): array
    {
        $tahapKe = (int) ($hr->tahap_ke ?? 1);
        $jenis = (string) ($hr->jenis_tahap ?? 'investigasi_awal');
        $labelTahap = match ($jenis) {
            'peninjauan_kembali' => "Putaran #{$tahapKe} (Peninjauan Kembali)",
            'revisi' => "Putaran #{$tahapKe} (Revisi Investigasi)",
            default => $tahapKe > 1 ? "Putaran #{$tahapKe}" : 'Putaran #1 (Investigasi Awal)',
        };

        return [
            'id' => (int) ($hr->id ?? 0),
            'pengaduan_id' => (int) $hr->pengaduan_id,
            'tahap_ke' => $tahapKe,
            'jenis_tahap' => $jenis,
            'label_tahap' => $labelTahap,
            'eksekutor' => $hr->eksekutor ?? null,
            'eksekutor_divisi_kadiv' => $hr->eksekutor_divisi_kadiv ?? null,
            'petugas_investigasi' => $hr->petugas_investigasi ?? null,
            'oleh' => $hr->oleh ?? 'Tim Investigator',
            'role' => $hr->role ?? 'tpdpk',
            'kesimpulan_investigasi' => $hr->kesimpulan_investigasi ?? null,
            'hasil_investigasi' => $hr->hasil_investigasi ?? null,
            'surat_rekomendasi' => $hr->surat_rekomendasi ?? null,
            'catatan_peninjauan_kembali' => $hr->catatan_peninjauan_kembali ?? null,
            'investigasi_foto' => PgArrayHelper::parse($hr->investigasi_foto ?? null),
            'investigasi_dokumen' => PgArrayHelper::parse($hr->investigasi_dokumen ?? null),
            'investigasi_video' => PgArrayHelper::parse($hr->investigasi_video ?? null),
            'investigasi_voice' => PgArrayHelper::parse($hr->investigasi_voice ?? null),
            'tanggal' => $hr->tanggal ? (string) $hr->tanggal : null,
        ];
    }

    public static function buildTimelineSummary(
        int $tahapKe,
        string $jenisTahap,
        ?string $kesimpulan,
        ?string $petugas,
        ?string $hasil,
        ?string $rekomendasi,
        array $foto,
        array $dokumen,
        array $video,
        array $voice
    ): string {
        $kesLabel = strtolower((string) $kesimpulan) === 'terbukti' ? 'TERBUKTI' : 'TIDAK TERBUKTI';
        $tahapText = $jenisTahap === 'peninjauan_kembali'
            ? "Putaran #{$tahapKe} - Peninjauan Kembali"
            : ($jenisTahap === 'revisi' ? "Putaran #{$tahapKe} - Revisi" : "Putaran #{$tahapKe}");

        $parts = ["[{$tahapText}] Kesimpulan: {$kesLabel}"];
        if (! empty(trim((string) $petugas))) {
            $parts[] = 'Petugas: ' . trim((string) $petugas);
        }
        if (! empty(trim((string) $hasil))) {
            $parts[] = 'Temuan: ' . trim((string) $hasil);
        }
        if (! empty(trim((string) $rekomendasi))) {
            $parts[] = 'Rekomendasi: ' . trim((string) $rekomendasi);
        }

        $lampiranParts = [];
        if (count($foto) > 0) $lampiranParts[] = count($foto) . ' Foto';
        if (count($dokumen) > 0) $lampiranParts[] = count($dokumen) . ' Dokumen';
        if (count($video) > 0) $lampiranParts[] = count($video) . ' Video';
        if (count($voice) > 0) $lampiranParts[] = count($voice) . ' Audio';
        if (! empty($lampiranParts)) {
            $parts[] = 'Bukti: ' . implode(', ', $lampiranParts);
        }

        return implode(' | ', $parts);
    }
}
