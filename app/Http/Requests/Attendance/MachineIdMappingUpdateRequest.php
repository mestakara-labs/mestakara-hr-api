<?php

namespace App\Http\Requests\Attendance;

use App\Enums\MachineIdMatchMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Ubah pasangan ID mesin: { employee_id|null, match_method } (abaikan = employee_id null + ignored).
 */
class MachineIdMappingUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Wajib kecuali match_method = ignored. */
            'employee_id' => ['nullable', 'uuid'],
            'match_method' => ['required', Rule::enum(MachineIdMatchMethod::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.uuid' => 'Karyawan tidak ditemukan',
            'match_method.required' => 'Cara pencocokan wajib diisi',
            'match_method.enum' => 'Cara pencocokan harus manual_picked, manual_name_confirmed, atau ignored',
        ];
    }

    public function matchMethod(): MachineIdMatchMethod
    {
        return MachineIdMatchMethod::from($this->validated('match_method'));
    }
}
