<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\UserDevice;
use App\Services\Mobile\MobileTokenService;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware "mobile" untuk semua route /mobile/* (setelah auth:sanctum):
 *
 *   - Token harus token aplikasi mobile (token web ditolak 401 code token_invalid).
 *   - Akun aktif & terhubung ke karyawan (403 account_inactive / no_employee).
 *   - Perangkat token masih terikat (ikatan dilepas admin → 401 device_unbound).
 *   - Header X-Pending-Events (jumlah absen tertunda di HP) disimpan ke user_devices, bersama last_seen_at.
 *   - Respons diberi header x-server-time.
 */
class EnsureMobileSession
{
    public function __construct(private MobileTokenService $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! MobileTokenService::isMobileToken($token)) {
            throw new MobileException(401, 'Sesi tidak berlaku. Silakan login di aplikasi.', 'token_invalid');
        }
        if (! $user->is_active) {
            throw new MobileException(403, 'Akun ini sudah dinonaktifkan. Hubungi Superadmin.', 'account_inactive');
        }
        if ($user->employee_id === null) {
            throw new MobileException(403, 'Akun ini belum terhubung ke data karyawan. Hubungi Superadmin.', 'no_employee');
        }

        $device = UserDevice::query()->find($this->tokens->deviceIdOfToken($token));
        if ($device === null || $device->unbound_at !== null) {
            $token->delete();
            throw new MobileException(401, 'Ikatan HP sudah dilepas Superadmin. Silakan login kembali.', 'device_unbound');
        }

        $this->recordDeviceActivity($request, $device);
        $request->attributes->set('mobile_device', $device);

        $response = $next($request);
        $response->headers->set('x-server-time', LocalTime::isoInstant(now()));

        return $response;
    }

    /** Simpan X-Pending-Events & last_seen_at (satu UPDATE kecil per permintaan). */
    private function recordDeviceActivity(Request $request, UserDevice $device): void
    {
        $values = ['last_seen_at' => now()];
        $pending = $request->header('X-Pending-Events');
        if ($pending !== null && preg_match('/^\d{1,6}$/', trim($pending))) {
            $values['pending_events_count'] = (int) trim($pending);
            $values['pending_reported_at'] = now();
        }

        UserDevice::query()->whereKey($device->id)->update($values);
        $device->forceFill($values);
    }
}
