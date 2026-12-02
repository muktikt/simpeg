<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TurnstileService
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /**
     * Memverifikasi token Cloudflare Turnstile ke endpoint siteverify Cloudflare.
     *
     * @return array{success: bool, skipped?: bool, message?: string}
     */
    public static function verify(?string $token, ?string $remoteIp = null): array
    {
        $secret = (string) (config('services.turnstile.secret_key') ?: env('TURNSTILE_SECRET_KEY') ?: '');
        if ($secret === '') {
            return ['success' => true, 'skipped' => true];
        }

        $cleanToken = trim((string) $token);
        if ($cleanToken === '') {
            return [
                'success' => false,
                'message' => 'Harap selesaikan verifikasi Cloudflare Turnstile terlebih dahulu.',
            ];
        }

        try {
            $payload = [
                'secret' => $secret,
                'response' => $cleanToken,
            ];
            if (! empty($remoteIp)) {
                $payload['remoteip'] = $remoteIp;
            }

            $response = Http::asForm()->timeout(8)->post(self::VERIFY_URL, $payload);

            if ($response->successful() && $response->json('success') === true) {
                return ['success' => true];
            }

            if ($response->successful()) {
                return [
                    'success' => false,
                    'message' => 'Verifikasi Cloudflare Turnstile gagal atau kedaluwarsa. Silakan ulangi verifikasi.',
                ];
            }

            Log::warning('Turnstile siteverify returned non-2xx HTTP ' . $response->status());
        } catch (\Throwable $e) {
            Log::warning('Turnstile siteverify request failed: ' . $e->getMessage());
        }

        return [
            'success' => false,
            'message' => 'Gagal memverifikasi keamanan Cloudflare Turnstile. Silakan coba lagi.',
        ];
    }
}
