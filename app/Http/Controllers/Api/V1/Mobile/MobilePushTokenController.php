<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\UserDevice;
use App\Services\Mobile\MobileTokenService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Token push FCM perangkat yang sedang dipakai (satu HP terikat = satu token).
 *
 *   POST   /mobile/devices/push-token { token, platform: android|ios }  -> 204  simpan / ganti token
 *   DELETE /mobile/devices/push-token { token }                         -> 204  hapus (dipanggil sebelum logout; tidak ada = tetap 204)
 *
 * Token yang sama di perangkat lain (HP dipakai login akun lain) dikosongkan dulu, supaya push tidak salah orang.
 * Logout juga mengosongkan token perangkat itu di server.
 */
class MobilePushTokenController extends Controller
{
    public function __construct(private MobileTokenService $tokens) {}

    /**
     * Simpan token push
     */
    public function store(Request $request): Response
    {
        $input = $request->validate([
            /** Token registrasi FCM dari aplikasi. */
            'token' => ['required', 'string', 'max:512'],
            /** Platform HP: android atau ios. */
            'platform' => ['nullable', 'in:android,ios'],
        ]);

        $deviceId = $this->tokens->deviceIdOfToken($request->user()->currentAccessToken());
        DB::transaction(function () use ($input, $deviceId) {
            UserDevice::query()->where('push_token', $input['token'])->whereKeyNot($deviceId)
                ->update(['push_token' => null, 'push_token_updated_at' => now()]);
            UserDevice::query()->whereKey($deviceId)->update([
                'push_token' => $input['token'],
                'push_token_updated_at' => now(),
            ]);
        });

        return response()->noContent();
    }

    /**
     * Hapus token push
     */
    public function destroy(Request $request): Response
    {
        $input = $request->validate(['token' => ['required', 'string', 'max:512']]);

        UserDevice::query()
            ->where('user_id', $request->user()->id)
            ->where('push_token', $input['token'])
            ->update(['push_token' => null, 'push_token_updated_at' => now()]);

        return response()->noContent();
    }
}
