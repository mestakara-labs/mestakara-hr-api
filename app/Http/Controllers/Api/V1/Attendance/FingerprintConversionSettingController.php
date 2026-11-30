<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\FingerprintConversionSettingRequest;
use App\Http\Resources\Attendance\FingerprintConversionSettingResource;
use App\Models\FingerprintConversionSetting;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Pengaturan aturan Konversi Finger Print (satu set untuk seluruh unit). Berlaku untuk pratinjau & penerapan
 * berikutnya; nilai saat diterapkan disalin ke konversi (rules_snapshot).
 *
 *   GET /fingerprint-conversion-settings   pengaturan (absensi.kelola)
 *   PUT /fingerprint-conversion-settings   ubah (master.kelola = Superadmin)
 */
class FingerprintConversionSettingController extends Controller
{
    /**
     * Pengaturan konversi finger print
     */
    public function show(): JsonResponse
    {
        return ApiResponse::success(
            FingerprintConversionSettingResource::make(FingerprintConversionSetting::current()),
            'Pengaturan konversi finger print.',
        );
    }

    /**
     * Ubah pengaturan konversi finger print
     */
    public function update(FingerprintConversionSettingRequest $request): JsonResponse
    {
        $setting = FingerprintConversionSetting::current();
        $setting->update([...$request->validated(), 'updated_by' => auth()->id()]);

        return ApiResponse::success(
            FingerprintConversionSettingResource::make($setting->fresh('updater')),
            'Pengaturan konversi finger print berhasil disimpan.',
        );
    }
}
