<?php

namespace App\Http\Resources\Attendance;

use App\Models\FingerprintConversionSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pengaturan Konversi Finger Print. Controller wajib memuat relasi updater (current() sudah memuatnya).
 *
 * @mixin FingerprintConversionSetting
 */
class FingerprintConversionSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'night_shift_carry_over' => $this->night_shift_carry_over,
            /** null = belum pernah diubah. */
            'updated_by' => $this->updater === null ? null : ['id' => $this->updater->id, 'name' => $this->updater->name],
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
