<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Pilihan karyawan untuk tab Pemetaan (di luar konversi): ?machine_name=&search=.
 */
class MachineIdEmployeeOptionsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Nama di mesin, untuk mengurutkan menurut kemiripan. */
            'machine_name' => ['nullable', 'string', 'max:100'],
            /** Cari nama / No. Registrasi. */
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }
}
