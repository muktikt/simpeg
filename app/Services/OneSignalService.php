<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OneSignalService
{
    /**
     * Helper untuk mendapatkan OneSignal App ID dari konfigurasi atau env.
     */
    public static function getAppId(): ?string
    {
        return config('services.onesignal.app_id') ?: env('ONESIGNAL_APP_ID');
    }

    /**
     * Helper untuk mendapatkan OneSignal REST API Key dari konfigurasi atau env.
     */
    public static function getRestApiKey(): ?string
    {
        return config('services.onesignal.rest_api_key') ?: env('ONESIGNAL_REST_API_KEY');
    }

    /**
     * Memetakan role web/input ke nilai kolom `pegawai.role` (lowercase) di PostgreSQL.
     */
    public static function expandDbRoles(array $roles): array
    {
        $expanded = [];
        foreach ($roles as $r) {
            $rLow = strtolower(trim((string) $r));
            if ($rLow === '') {
                continue;
            }
            $expanded[] = $rLow;
            if ($rLow === 'pegawai' || $rLow === 'kasir') {
                $expanded[] = 'pegawai';
                $expanded[] = 'kasir';
            } elseif ($rLow === 'kadiv' || $rLow === 'kadivkategori') {
                $expanded[] = 'kadiv';
                $expanded[] = 'kadivkategori';
            } elseif ($rLow === 'dirut' || $rLow === 'direktur') {
                $expanded[] = 'dirut';
                $expanded[] = 'direktur';
            } elseif ($rLow === 'keu' || $rLow === 'keuangan') {
                $expanded[] = 'keu';
                $expanded[] = 'keuangan';
            } elseif ($rLow === 'sdm' || $rLow === 'admin') {
                $expanded[] = 'sdm';
                $expanded[] = 'admin';
            }
        }
        return array_values(array_unique($expanded));
    }

    /**
     * Memetakan role ke nilai tag `role` di Mobile App (UserRole.name lowercase).
     */
    public static function expandTagRoles(array $roles): array
    {
        $tags = [];
        foreach ($roles as $r) {
            $rLow = strtolower(trim((string) $r));
            if ($rLow === '') {
                continue;
            }
            $tags[] = match ($rLow) {
                'kadiv', 'kadivkategori' => 'kadivkategori',
                'dirut', 'direktur' => 'direktur',
                'kasir', 'pegawai' => 'pegawai',
                'keu', 'keuangan' => 'keuangan',
                'admin', 'sdm' => 'sdm',
                default => $rLow,
            };
        }
        return array_values(array_unique($tags));
    }

    /**
     * Kirim Push Notification ke seluruh perangkat HP pegawai via OneSignal.
     * Sekaligus otomatis mencatat ke tabel `notifikasi` di database (Lonceng In-App Mobile).
     */
    public static function kirimPengumuman(string $judul, string $isi, array $targetRoles = [], array $customData = []): bool
    {
        $cleanIsi = mb_substr(strip_tags($isi), 0, 160);
        $targetAll = empty($targetRoles) || count($targetRoles) >= 7;

        // 1. Simpan ke tabel `notifikasi` PostgreSQL (Lonceng In-App Web & Mobile)
        try {
            $pegawaiQuery = DB::table('pegawai')->select('id', 'role');
            if (! $targetAll) {
                $dbRoles = self::expandDbRoles($targetRoles);
                if (! empty($dbRoles)) {
                    $pegawaiQuery->whereIn(DB::raw('LOWER(role)'), $dbRoles);
                }
            }
            $pIds = $pegawaiQuery->pluck('id')->toArray();
            self::simpanKeTabelNotifikasiFromCustomData($pIds, $judul, $cleanIsi, $customData);
        } catch (\Throwable $e) {
            Log::warning('OneSignalService: Gagal sync pengumuman ke DB notifikasi: ' . $e->getMessage());
        }

        // 2. Kirim Push Notification OneSignal Cloud ke Mobile
        $payload = [
            'target_channel' => 'push',
            'headings' => [
                'en' => $judul,
                'id' => $judul,
            ],
            'contents' => [
                'en' => $cleanIsi,
                'id' => $cleanIsi,
            ],
            'data' => array_merge([
                'type' => 'pengumuman',
                'judul' => $judul,
                'waktu' => now()->toIso8601String(),
            ], $customData),
        ];

        if (! $targetAll) {
            $tagRoles = self::expandTagRoles($targetRoles);
            $filters = [];
            foreach ($tagRoles as $index => $tagRole) {
                if ($index > 0) {
                    $filters[] = ['operator' => 'OR'];
                }
                $filters[] = [
                    'field' => 'tag',
                    'key' => 'role',
                    'relation' => '=',
                    'value' => $tagRole,
                ];
            }
            $payload['filters'] = $filters;
        } else {
            $payload['included_segments'] = ['Total Subscriptions'];
        }

        return self::postToOneSignal($payload, 'Pengumuman: ' . $judul);
    }

    /**
     * Kirim Push Notification ke satu atau beberapa NIK pegawai tertentu via OneSignal.
     * Sekaligus otomatis mencatat ke tabel `notifikasi` di database (Lonceng In-App Web & Mobile).
     */
    public static function kirimNotifikasiPegawai(string|array $niks, string $judul, string $isi, array $customData = []): bool
    {
        if (empty($niks)) {
            return false;
        }

        $nikList = array_values(array_filter(
            array_map(fn ($n) => trim((string) $n), is_array($niks) ? $niks : [$niks]),
            fn ($n) => $n !== ''
        ));
        if (empty($nikList)) {
            return false;
        }

        $nikList = array_map('strval', $nikList);
        $cleanIsi = mb_substr(strip_tags($isi), 0, 160);

        // 1. Simpan ke tabel `notifikasi` PostgreSQL
        try {
            $pIds = DB::table('pegawai')
                ->whereIn('nik', $nikList)
                ->pluck('id')
                ->toArray();
            self::simpanKeTabelNotifikasiFromCustomData($pIds, $judul, $cleanIsi, $customData);
        } catch (\Throwable $e) {
            Log::warning('OneSignalService: Gagal sync pegawai ke DB notifikasi: ' . $e->getMessage());
        }

        // 2. Kirim Push Notification OneSignal Cloud ke Mobile
        $payload = [
            'include_aliases' => [
                'external_id' => $nikList,
            ],
            'include_external_user_ids' => $nikList,
            'target_channel' => 'push',
            'headings' => [
                'en' => $judul,
                'id' => $judul,
            ],
            'contents' => [
                'en' => $cleanIsi,
                'id' => $cleanIsi,
            ],
            'data' => array_merge([
                'type' => $customData['type'] ?? 'umum',
                'judul' => $judul,
                'waktu' => now()->toIso8601String(),
            ], $customData),
        ];

        return self::postToOneSignal($payload, 'NIK(' . implode(',', $nikList) . '): ' . $judul);
    }

    /**
     * Kirim Push Notification ke seluruh pegawai dengan role tertentu.
     * Opsional: saring divisi Kadiv (`administrasi` / `teknik`) bila relevan.
     */
    public static function kirimNotifikasiRole(
        array $roles,
        string $judul,
        string $isi,
        array $customData = [],
        ?string $divisiKadiv = null
    ): bool {
        if (empty($roles)) {
            return false;
        }

        $cleanIsi = mb_substr(strip_tags($isi), 0, 160);
        $dbRoles = self::expandDbRoles($roles);
        $tagRoles = self::expandTagRoles($roles);
        $cleanDivisi = $divisiKadiv ? strtolower(trim($divisiKadiv)) : null;

        // 1. Simpan ke tabel `notifikasi` PostgreSQL
        try {
            $query = DB::table('pegawai')
                ->whereIn(DB::raw('LOWER(role)'), $dbRoles);

            if ($cleanDivisi && in_array('kadivkategori', $dbRoles, true)) {
                $query->where(function ($q) use ($cleanDivisi) {
                    $q->whereRaw("LOWER(COALESCE(divisi_kadiv, '')) = ?", [$cleanDivisi])
                      ->orWhereNull('divisi_kadiv');
                });
            }

            $pIds = $query->pluck('id')->toArray();
            self::simpanKeTabelNotifikasiFromCustomData($pIds, $judul, $cleanIsi, $customData);
        } catch (\Throwable $e) {
            Log::warning('OneSignalService: Gagal sync role ke DB notifikasi: ' . $e->getMessage());
        }

        // 2. Kirim Push Notification OneSignal Cloud ke Mobile
        $roleFilters = [];
        foreach ($tagRoles as $index => $roleTag) {
            if ($index > 0) {
                $roleFilters[] = ['operator' => 'OR'];
            }
            $roleFilters[] = [
                'field' => 'tag',
                'key' => 'role',
                'relation' => '=',
                'value' => $roleTag,
            ];
        }

        if ($cleanDivisi && count($tagRoles) === 1 && $tagRoles[0] === 'kadivkategori') {
            $roleFilters[] = ['operator' => 'AND'];
            $roleFilters[] = [
                'field' => 'tag',
                'key' => 'divisi_kadiv',
                'relation' => '=',
                'value' => $cleanDivisi,
            ];
        }

        $payload = [
            'target_channel' => 'push',
            'filters' => $roleFilters,
            'headings' => [
                'en' => $judul,
                'id' => $judul,
            ],
            'contents' => [
                'en' => $cleanIsi,
                'id' => $cleanIsi,
            ],
            'data' => array_merge([
                'type' => $customData['type'] ?? 'umum',
                'judul' => $judul,
                'waktu' => now()->toIso8601String(),
            ], $customData),
        ];

        return self::postToOneSignal($payload, 'Role(' . implode(',', $tagRoles) . '): ' . $judul);
    }

    /**
     * Helper HTTP terpusat ke OneSignal REST API (mendukung Key v2 `os_v2_app_*` & legacy Basic).
     */
    protected static function postToOneSignal(array $payload, string $logLabel): bool
    {
        $appId = self::getAppId();
        $restApiKey = self::getRestApiKey();

        if (empty($appId)) {
            Log::warning('OneSignal App ID belum diset.');
            return false;
        }

        if (empty($restApiKey)) {
            Log::warning('OneSignal REST API Key belum diset.');
            return false;
        }

        $finalPayload = array_merge([
            'app_id' => $appId,
            'priority' => 10,
            'android_visibility' => 1,
            'existing_android_channel_id' => 'simpeg_urgent_channel',
            'small_icon' => 'ic_stat_onesignal_default',
            'large_icon' => 'ic_launcher',
            'android_accent_color' => 'FF0D2C6E',
            'android_group' => 'simpeg_' . substr(md5($logLabel . microtime(true)), 0, 12),
            'ttl' => 43200,
        ], $payload);

        $isV2Key = str_starts_with($restApiKey, 'os_v2_');
        $authSchemes = $isV2Key ? ['Key', 'Basic'] : ['Basic', 'Key'];
        $endpoints = $isV2Key
            ? ['https://api.onesignal.com/notifications', 'https://onesignal.com/api/v1/notifications']
            : ['https://onesignal.com/api/v1/notifications', 'https://api.onesignal.com/notifications'];

        foreach ($endpoints as $endpoint) {
            foreach ($authSchemes as $scheme) {
                try {
                    $response = Http::timeout(10)
                        ->withHeaders([
                            'Authorization' => $scheme . ' ' . $restApiKey,
                            'Accept' => 'application/json',
                        ])
                        ->post($endpoint, $finalPayload);

                    if ($response->successful()) {
                        Log::info("OneSignal Push OK [{$logLabel}] via {$endpoint} ({$scheme})");
                        return true;
                    }

                    Log::warning("OneSignal Response Error [{$logLabel}] {$endpoint} ({$scheme}) HTTP {$response->status()}: " . $response->body());
                } catch (\Throwable $e) {
                    Log::error("OneSignal Exception [{$logLabel}] {$endpoint} ({$scheme}): " . $e->getMessage());
                }
            }
        }

        return false;
    }

    /**
     * Ekstrak foreign key ID (pengumuman_id, pengaduan_id, task_id) secara konsisten.
     */
    protected static function simpanKeTabelNotifikasiFromCustomData(
        array $pegawaiIds,
        string $judul,
        string $pesan,
        array $customData
    ): void {
        $type = strtolower((string) ($customData['type'] ?? ''));

        $pengumumanId = isset($customData['pengumuman_id'])
            ? (int) $customData['pengumuman_id']
            : ($type === 'pengumuman' && ! empty($customData['id']) ? (int) $customData['id'] : null);

        $pengaduanId = isset($customData['pengaduan_id'])
            ? (int) $customData['pengaduan_id']
            : ($type === 'pengaduan' && ! empty($customData['id']) ? (int) $customData['id'] : null);

        $taskId = isset($customData['task_id'])
            ? (int) $customData['task_id']
            : ($type === 'task' && ! empty($customData['id']) ? (int) $customData['id'] : null);

        self::simpanKeTabelNotifikasi($pegawaiIds, $judul, $pesan, $pengumumanId, $pengaduanId, $taskId);
    }

    /**
     * Simpan riwayat notifikasi ke tabel `notifikasi` (Lonceng In-App Web & Mobile) dengan deduplikasi 10 detik.
     */
    protected static function simpanKeTabelNotifikasi(
        array $pegawaiIds,
        string $judul,
        string $pesan,
        ?int $pengumumanId = null,
        ?int $pengaduanId = null,
        ?int $taskId = null
    ): void {
        $uniquePids = array_values(array_filter(array_unique($pegawaiIds)));
        if (empty($uniquePids)) {
            return;
        }

        try {
            $now = now();
            $tenSecondsAgo = now()->subSeconds(10);
            $alreadyNotifiedPids = DB::table('notifikasi')
                ->whereIn('untuk_pegawai_id', $uniquePids)
                ->where('judul', $judul)
                ->where('pesan', $pesan)
                ->where('waktu', '>=', $tenSecondsAgo)
                ->pluck('untuk_pegawai_id')
                ->toArray();

            $duplicateMap = array_flip($alreadyNotifiedPids);

            $rows = [];
            foreach ($uniquePids as $pid) {
                if (isset($duplicateMap[$pid])) {
                    continue;
                }
                $row = [
                    'untuk_pegawai_id' => $pid,
                    'judul' => $judul,
                    'pesan' => $pesan,
                    'dibaca' => false,
                    'waktu' => $now,
                    'created_at' => $now,
                ];
                if ($pengumumanId !== null && $pengumumanId > 0) {
                    $row['pengumuman_id'] = $pengumumanId;
                }
                if ($pengaduanId !== null && $pengaduanId > 0) {
                    $row['pengaduan_id'] = $pengaduanId;
                }
                if ($taskId !== null && $taskId > 0) {
                    $row['task_id'] = $taskId;
                }
                $rows[] = $row;
            }

            if (! empty($rows)) {
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::table('notifikasi')->insert($chunk);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('OneSignalService: Gagal simpan ke tabel notifikasi DB: ' . $e->getMessage());
        }
    }
}
