<?php

namespace App\Services\Mobile;

use App\Enums\AccountEventType;
use App\Models\User;
use App\Models\UserAccountEvent;
use App\Models\UserDevice;
use App\Support\Mobile\MobileException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * LOGIN APLIKASI MOBILE (PRD AUTH-01, AUTH-07):
 *
 *   422 invalid_credentials  pengenal / kata sandi salah (pesan sama untuk keduanya)
 *   403 account_inactive     akun dinonaktifkan
 *   403 no_employee          akun belum terhubung ke data karyawan
 *   403 device_bound         akun sudah terikat ke HP lain (pindah HP lewat admin: lepas ikatan)
 *
 * Login pertama (atau setelah ikatan dilepas) mengikat akun ke device_id dan dicatat di riwayat akun.
 */
class MobileAuthService
{
    public const DEVICE_BOUND_MESSAGE = 'Satu akun hanya untuk satu HP. Untuk pindah HP, minta Superadmin melepas ikatan HP lama.';

    public function __construct(private MobileTokenService $tokens) {}

    /**
     * @param  array{login: string, password: string, device_id: string, device_name?: ?string, platform?: ?string, os_version?: ?string, app_version?: ?string}  $input
     * @return array{user: User, tokens: array{access_token: string, refresh_token: string, expires_in: int}}
     */
    public function login(array $input): array
    {
        $user = User::findByLogin($input['login']);
        if ($user === null || ! Hash::check($input['password'], $user->password)) {
            throw new MobileException(422, 'Pengenal akun atau kata sandi salah.', 'invalid_credentials');
        }
        if (! $user->is_active) {
            throw new MobileException(403, 'Akun ini sudah dinonaktifkan. Hubungi Superadmin.', 'account_inactive');
        }
        if ($user->employee_id === null) {
            throw new MobileException(403, 'Akun ini belum terhubung ke data karyawan. Hubungi Superadmin.', 'no_employee');
        }

        return DB::transaction(function () use ($user, $input) {
            $device = UserDevice::query()->where('user_id', $user->id)->whereNull('unbound_at')->lockForUpdate()->first();
            if ($device !== null && ! hash_equals($device->device_id, $input['device_id'])) {
                throw new MobileException(403, self::DEVICE_BOUND_MESSAGE, 'device_bound');
            }

            $details = array_filter([
                'name' => $input['device_name'] ?? null,
                'platform' => $input['platform'] ?? null,
                'os_version' => $input['os_version'] ?? null,
                'app_version' => $input['app_version'] ?? null,
            ], fn ($value) => $value !== null && $value !== '');

            if ($device === null) {
                $device = UserDevice::query()->create([
                    ...$details,
                    'user_id' => $user->id,
                    'device_id' => $input['device_id'],
                    'bound_at' => now(),
                    'last_seen_at' => now(),
                ]);
                UserAccountEvent::record($user, AccountEventType::FirstLoginBound, $device->name, actor: $user);
            } else {
                $device->update([...$details, 'last_seen_at' => now()]);
            }

            $user->forceFill(['last_login_at' => now()])->save();

            return ['user' => $user, 'tokens' => $this->tokens->issue($user, $device)];
        });
    }
}
