<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Saran karyawan untuk satu ID mesin: ?machine_id=&search=.
 */
class FingerprintSuggestionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** ID mesin di file konversi ini. */
            'machine_id' => ['required', 'string', 'max:20'],
            /** Cari nama / No. Registrasi. Kosong = karyawan dengan nama paling mirip. */
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'machine_id.required' => 'ID mesin wajib diisi',
        ];
    }
}
