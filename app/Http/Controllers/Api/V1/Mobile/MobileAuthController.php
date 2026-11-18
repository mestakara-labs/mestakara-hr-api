<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mobile\ChangePasswordRequest;
use App\Http\Requests\Mobile\MobileLoginRequest;
use App\Http\Requests\Mobile\MobileRefreshRequest;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Mobile\MobileAuthService;
use App\Services\Mobile\MobileMe;
use App\Services\Mobile\MobileTokenService;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Akun di aplikasi mobile (mobile/docs/API-MOBILE.md, mock_auth.dart).
 *
 *   POST /mobile/login             { login, password, device_id, device_name } -> { access_token, refresh_token, expires_in, user }
 *   POST /mobile/refresh           { refresh_token, device_id }               -> { access_token, refresh_token, expires_in }
 *   POST /mobile/logout                                                       -> null
 *   GET  /mobile/me                                                           -> user
 *   POST /mobile/change-password   { current_password, new_password, new_password_confirmation }
 *   GET  /mobile/server-time                                                  -> { now }
 */
class MobileAuthController extends Controller
{
    /**
     * Login aplikasi mobile
     *
     * 422 invalid_credentials, 403 account_inactive / no_employee / device_bound.
     */
    public function login(MobileLoginRequest $request, MobileAuthService $auth, MobileMe $me): JsonResponse
    {
        $result = $auth->login($request->validated());
        $this->recordPendingEvents($request, $result['user']);

        return MobileResponse::ok([...$result['tokens'], 'user' => $me->of($result['user'])]);
    }

    /**
     * Perbarui token
     *
     * Pasangan token baru; refresh token diperpanjang 30 hari (sliding). 401 refresh_invalid.
     */
    public function refresh(MobileRefreshRequest $request, MobileTokenService $tokens): JsonResponse
    {
        return MobileResponse::ok($tokens->refresh((string) $request->input('refresh_token'), (string) $request->input('device_id')));
    }

    /**
     * Logout aplikasi mobile
     *
     * Mencabut token perangkat ini. Aplikasi sendiri yang menolak logout selama masih ada absen tertunda (AUTH-11).
     */
    public function logout(Request $request, MobileTokenService $tokens): JsonResponse
    {
        $tokens->logout($request->user(), $request->user()->currentAccessToken());

        return MobileResponse::ok(null);
    }

    /**
     * Data pengguna & kemampuan
     */
    public function me(Request $request, MobileMe $me): JsonResponse
    {
        return MobileResponse::ok($me->of($request->user()));
    }

    /**
     * Ganti kata sandi
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! Hash::check((string) $request->input('current_password'), $user->password)) {
            throw new MobileException(422, 'Kata sandi saat ini salah.', 'wrong_password');
        }

        $user->update(['password' => (string) $request->input('new_password')]);

        return MobileResponse::ok(['message' => 'Kata sandi berhasil diganti.']);
    }

    /**
     * Waktu server
     */
    public function serverTime(): JsonResponse
    {
        return MobileResponse::ok(['now' => LocalTime::isoInstant(now())]);
    }

    /** Login juga membawa X-Pending-Events (opsional): simpan ke perangkat yang baru terikat. */
    private function recordPendingEvents(Request $request, User $user): void
    {
        $pending = $request->header('X-Pending-Events');
        if ($pending === null || ! preg_match('/^\d{1,6}$/', trim($pending))) {
            return;
        }

        UserDevice::query()->where('user_id', $user->id)->whereNull('unbound_at')->update([
            'pending_events_count' => (int) trim($pending),
            'pending_reported_at' => now(),
        ]);
    }
}
