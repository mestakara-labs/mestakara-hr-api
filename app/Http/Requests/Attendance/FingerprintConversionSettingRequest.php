<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Ubah pengaturan aturan Konversi Finger Print.
 */
class FingerprintConversionSettingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /**
             * Scan pulang shift malam dihitung untuk hari sebelumnya, mengikuti Jadwal Kerja (tanpa jam batas tetap).
             */
            'night_shift_carry_over' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'night_shift_carry_over.required' => 'Aturan shift malam wajib diisi',
            'night_shift_carry_over.boolean' => 'Aturan shift malam harus aktif atau nonaktif',
        ];
    }
}
