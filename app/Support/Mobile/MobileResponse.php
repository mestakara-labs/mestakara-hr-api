<?php

namespace App\Support\Mobile;

use Illuminate\Http\JsonResponse;

/**
 * Bentuk respons API mobile (/api/v1/mobile/*), sesuai mobile/docs/API-MOBILE.md:
 *
 *   sukses  { "data": ..., "meta": ... }                  (meta hanya bila ada)
 *   gagal   { "message": "...", "code": "kode", "data": ..., "errors": {...} }
 *
 * Setiap respons membawa header x-server-time (waktu server, ISO 8601 zona unit).
 */
final class MobileResponse
{
    /** @param  array<string, mixed>|null  $meta */
    public static function ok(mixed $data, ?array $meta = null, int $status = 200): JsonResponse
    {
        $body = ['data' => $data];
        if ($meta !== null) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }

    /** @param  array<string, list<string>>|null  $errors */
    public static function error(int $status, string $message, string $code, mixed $data = null, ?array $errors = null): JsonResponse
    {
        $body = ['message' => $message, 'code' => $code];
        if ($data !== null) {
            $body['data'] = $data;
        }
        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
