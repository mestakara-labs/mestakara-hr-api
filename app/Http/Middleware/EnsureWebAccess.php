<?php

namespace App\Http\Middleware;

use App\Services\Mobile\MobileTokenService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware "web-account" untuk semua route web (dashboard) setelah auth:sanctum:
 * akun tanpa peran (hanya aplikasi mobile) dan token aplikasi mobile ditolak 403.
 */
class EnsureWebAccess
{
    public const DENIED_MESSAGE = 'Akun ini tidak punya akses web.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($user === null || ! $user->hasWebAccess() || ($token instanceof PersonalAccessToken && MobileTokenService::isMobileToken($token))) {
            abort(403, self::DENIED_MESSAGE);
        }

        return $next($request);
    }
}
