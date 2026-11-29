<?php

namespace App\Services\Mobile;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pengirim push Firebase Cloud Messaging HTTP v1, TANPA paket tambahan:
 *
 *   1. Token akses OAuth 2.0 Google dari service account (JWT RS256 ditandatangani openssl), disimpan di cache ± 55 menit.
 *   2. POST https://fcm.googleapis.com/v1/projects/{project}/messages:send untuk satu token perangkat.
 *
 * Konfigurasi: config('services.fcm') = { project_id, credentials (path file JSON service account) }.
 * Belum dikonfigurasi = isConfigured() false; pemanggil melewati push.
 */
class FcmClient
{
    public const SENT = 'sent';

    /** Token perangkat tidak berlaku lagi (UNREGISTERED / INVALID_ARGUMENT): hapus dari perangkat. */
    public const INVALID_TOKEN = 'invalid_token';

    public const ANDROID_CHANNEL = 'server_notice';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const ACCESS_TOKEN_CACHE_KEY = 'fcm:access-token';

    private const ACCESS_TOKEN_TTL_SECONDS = 3300;

    public function isConfigured(): bool
    {
        $path = config('services.fcm.credentials');

        return filled(config('services.fcm.project_id')) && is_string($path) && is_file($path);
    }

    /**
     * Kirim satu pesan ke satu token perangkat. Gagal sementara (jaringan, 5xx, 429) = RuntimeException supaya job
     * antrean mencoba ulang.
     *
     * @param  array{title: string, body: string}|null  $notification  null = pesan data saja (tanpa pop-up)
     * @param  array<string, string>  $data
     * @return self::SENT|self::INVALID_TOKEN
     */
    public function send(string $token, ?array $notification, array $data): string
    {
        $message = ['token' => $token, 'data' => (object) $data, 'android' => ['priority' => 'high']];
        if ($notification !== null) {
            $message['notification'] = $notification;
            // Channel Android "Pemberitahuan" yang dibuat aplikasi.
            $message['android']['notification'] = ['channel_id' => self::ANDROID_CHANNEL];
        }

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->timeout(10)
            ->post('https://fcm.googleapis.com/v1/projects/'.config('services.fcm.project_id').'/messages:send', ['message' => $message]);

        if ($response->successful()) {
            return self::SENT;
        }

        $status = (string) $response->json('error.status');
        $details = collect((array) $response->json('error.details'))->pluck('errorCode')->filter()->all();
        if ($status === 'NOT_FOUND' || $status === 'INVALID_ARGUMENT' || in_array('UNREGISTERED', $details, true) || in_array('INVALID_ARGUMENT', $details, true)) {
            return self::INVALID_TOKEN;
        }
        if ($response->status() === 401) {
            Cache::forget(self::ACCESS_TOKEN_CACHE_KEY);
        }

        throw new RuntimeException("FCM gagal ({$response->status()} {$status}).");
    }

    /** Token akses OAuth 2.0 (Bearer) untuk FCM, dari cache bila masih berlaku. */
    private function accessToken(): string
    {
        return Cache::remember(self::ACCESS_TOKEN_CACHE_KEY, self::ACCESS_TOKEN_TTL_SECONDS, function () {
            $credentials = $this->credentials();
            $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->signedJwt($credentials),
            ]);

            $token = $response->json('access_token');
            if (! $response->successful() || ! is_string($token)) {
                throw new RuntimeException("Token akses FCM gagal dibuat ({$response->status()}).");
            }

            return $token;
        });
    }

    /** @param  array{client_email: string, private_key: string}  $credentials */
    private function signedJwt(array $credentials): string
    {
        $now = time();
        $segments = [
            self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64Url(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ])),
        ];

        $signature = '';
        if (! openssl_sign(implode('.', $segments), $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Kunci service account FCM tidak bisa dipakai menandatangani.');
        }
        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    /** @return array{client_email: string, private_key: string} */
    private function credentials(): array
    {
        $json = json_decode((string) file_get_contents((string) config('services.fcm.credentials')), true);
        if (! is_array($json) || ! is_string($json['client_email'] ?? null) || ! is_string($json['private_key'] ?? null)) {
            throw new RuntimeException('File service account FCM tidak valid.');
        }

        return ['client_email' => $json['client_email'], 'private_key' => $json['private_key']];
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
