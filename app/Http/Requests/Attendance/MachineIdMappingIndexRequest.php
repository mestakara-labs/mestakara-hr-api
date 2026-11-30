<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Daftar pemetaan ID mesin: ?filter=manual|auto|all&search=&page=&per_page=.
 */
class MachineIdMappingIndexRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** manual = pasangan tersimpan, auto = cocok No. Registrasi, all = semua (bawaan). */
            'filter' => ['nullable', 'in:manual,auto,all'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function messages(): array
    {
        return [
            'filter.in' => 'Saringan harus manual, auto, atau all',
        ];
    }
}
