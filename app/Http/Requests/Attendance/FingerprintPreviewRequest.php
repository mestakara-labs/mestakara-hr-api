<?php

namespace App\Http\Requests\Attendance;

use App\Services\Attendance\Fingerprint\FingerprintPreview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Pratinjau konversi: ?search=&sub_unit_id=&flag=&page=&per_page=.
 */
class FingerprintPreviewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Cari nama / No. Registrasi / ID mesin. */
            'search' => ['nullable', 'string', 'max:100'],
            'sub_unit_id' => ['nullable', 'uuid'],
            /** Hanya karyawan yang punya sel bertanda ini. */
            'flag' => ['nullable', Rule::in(FingerprintPreview::flags()->all())],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ];
    }

    public function messages(): array
    {
        return [
            'flag.in' => 'Tanda harus salah satu dari: '.FingerprintPreview::flags()->implode(', '),
        ];
    }
}
