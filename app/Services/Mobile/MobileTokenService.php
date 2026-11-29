<?php

namespace App\Services\Mobile;

use App\Models\MobileRefreshToken;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\Mobile\MobileException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * TOKEN APLIKASI MOBILE (PRD AUTH-04 s.d. AUTH-06, 7.5):
 *
 *   access token   token Sanctum ber-ability "mobile", nama "mobile:<id user_devices>", berumur 1 jam
 *   refresh token  acak 64 karakter, disimpan sebagai hash SHA-256, terikat ke perangkat, berlaku 30 hari sejak
 *                  dipakai terakhir (sliding). Setiap refresh menerbitkan pasangan baru; token lama masih diterima
 *                  selama masa tenggang (bawaan 5 menit) supaya respons yang hilang tidak mengunci pengguna.
 *
 * Token web (login dashboard) TIDAK punya ability "mobile" dan tidak bisa dipakai di /mobile/*, begitu juga sebaliknya.
 */
class MobileTokenService
{
    public const ABILITY = 'mobile';

    public const TOKEN_NAME_PREFIX = 'mobile:';

    /**
     * Terbitkan pasangan token baru untuk perangkat ini.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     */
    public function issue(User $user, UserDevice $device): array
    {
        $minutes = (int) config('hr.mobile.access_token_minutes');
        $access = $user->createToken(self::TOKEN_NAME_PREFIX.$device->id, [self::ABILITY], now()->addMinutes($minutes));

        $plainRefresh = Str::random(64);
        MobileRefreshToken::query()->create([
            'user_id' => $user->id,
            'user_device_id' => $device->id,
            'token_hash' => hash('sha256', $plainRefresh),
            'expires_at' => now()->addDays((int) config('hr.mobile.refresh_token_days')),
        ]);

        return [
            'access_token' => $access->plainTextToken,
            'refresh_token' => $plainRefresh,
            'expires_in' => $minutes * 60,
        ];
    }

    /**
     * Tukar refresh token dengan pasangan baru. 401 code refresh_invalid bila token tidak dikenal, dicabut, kedaluwarsa,
     * lewat masa tenggang, atau dikirim dari perangkat lain.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int}
     */
    public function refresh(string $plainRefresh, string $deviceId): array
    {
        return DB::transaction(function () use ($plainRefresh, $deviceId) {
            $token = MobileRefreshToken::query()
                ->with(['device', 'user'])
                ->where('token_hash', hash('sha256', $plainRefresh))
                ->lockForUpdate()
                ->first();

            $graceEnds = $token?->rotated_at?->copy()->addMinutes((int) config('hr.mobile.refresh_grace_minutes'));
            $valid = $token !== null
                && $token->revoked_at === null
                && $token->expires_at->isFuture()
                && ($graceEnds === null || $graceEnds->isFuture())
                && $token->device !== null
                && $token->device->unbound_at === null
                && hash_equals($token->device->device_id, $deviceId)
                && $token->user !== null
                && $token->user->is_active;

            if (! $valid) {
                throw new MobileException(401, 'Sesi berakhir. Silakan login kembali; absen tertunda tetap aman di HP.', 'refresh_invalid');
            }

            $pair = $this->issue($token->user, $token->device);
            $newId = MobileRefreshToken::query()->where('token_hash', hash('sha256', $pair['refresh_token']))->value('id');
            if ($token->rotated_at === null) {
                $token->update(['rotated_at' => now(), 'replaced_by_id' => $newId]);
            }

            return $pair;
        });
    }

    /** Logout dari HP: cabut access token yang dipakai dan semua refresh token perangkat itu. */
    public function logout(User $user, ?PersonalAccessToken $current): void
    {
        $deviceId = $current === null ? null : $this->deviceIdOfToken($current);
        $current?->delete();
        if ($deviceId !== null) {
            MobileRefreshToken::query()->where('user_device_id', $deviceId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            // Sudah keluar dari HP ini: tidak menerima push lagi.
            UserDevice::query()->whereKey($deviceId)->update(['push_token' => null, 'push_token_updated_at' => now()]);
        }
    }

    /** Cabut SEMUA token mobile akun (access & refresh). Token web tidak tersentuh. */
    public function revokeMobile(User $user): void
    {
        $user->tokens()->where('name', 'like', self::TOKEN_NAME_PREFIX.'%')->delete();
        MobileRefreshToken::query()->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** Cabut SEMUA token web akun (mis. peran dicabut). Token mobile tidak tersentuh. */
    public function revokeWeb(User $user): void
    {
        $user->tokens()->where('name', 'not like', self::TOKEN_NAME_PREFIX.'%')->delete();
    }

    /** Cabut semua token akun, web dan mobile (mis. akun dinonaktifkan). */
    public function revokeAll(User $user): void
    {
        $user->tokens()->delete();
        MobileRefreshToken::query()->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** Token ini token aplikasi mobile? */
    public static function isMobileToken(?PersonalAccessToken $token): bool
    {
        return $token !== null && in_array(self::ABILITY, $token->abilities ?? [], true)
            && str_starts_with((string) $token->name, self::TOKEN_NAME_PREFIX);
    }

    /** id user_devices dari nama token mobile. */
    public function deviceIdOfToken(PersonalAccessToken $token): ?string
    {
        return self::isMobileToken($token) ? substr((string) $token->name, strlen(self::TOKEN_NAME_PREFIX)) : null;
    }

    /** Kedaluwarsa refresh token terbaru yang masih berlaku (untuk detail akun di web). */
    public function refreshExpiresAt(User $user): ?Carbon
    {
        $value = MobileRefreshToken::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->whereNull('rotated_at')
            ->where('expires_at', '>', now())
            ->max('expires_at');

        return $value === null ? null : Carbon::parse($value);
    }
}
