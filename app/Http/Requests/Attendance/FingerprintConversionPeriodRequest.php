<?php

namespace App\Http\Requests\Attendance;

use App\Enums\EmployeeCategory;
use Illuminate\Validation\Rule;

/**
 * Riwayat Konversi Finger Print: ?period=YYYY-MM&employee_category=casual|daily_worker&page=.
 * employee_category OPSIONAL: kosong = Casual + Daily Worker.
 */
class FingerprintConversionPeriodRequest extends AttendancePeriodRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Kategori karyawan: casual atau daily_worker. Kosong = keduanya. */
            'employee_category' => ['nullable', Rule::in(EmployeeCategory::dailyWageValues())],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** null = semua kategori berupah harian. */
    public function optionalCategory(): ?EmployeeCategory
    {
        return EmployeeCategory::tryFrom((string) $this->validated('employee_category'));
    }
}
