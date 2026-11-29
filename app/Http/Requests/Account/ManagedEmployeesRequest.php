<?php

namespace App\Http\Requests\Account;

use App\Services\Account\ManagedEmployeeService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Simpan daftar karyawan dikelola: { employee_ids: ["uuid", ...] } (mengganti seluruh daftar).
 * Aturan minimal satu & hanya karyawan aktif diperiksa ManagedEmployeeService (422 errors.employee_ids).
 */
class ManagedEmployeesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Id karyawan yang dikelola, minimal satu, semuanya karyawan aktif. */
            'employee_ids' => ['required', 'array'],
            'employee_ids.*' => ['string'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_ids.required' => ManagedEmployeeService::REQUIRED_MESSAGE,
            'employee_ids.array' => ManagedEmployeeService::REQUIRED_MESSAGE,
        ];
    }

    /** @return list<string> */
    public function employeeIds(): array
    {
        return array_values($this->validated('employee_ids'));
    }
}
