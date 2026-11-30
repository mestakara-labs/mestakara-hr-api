<?php

namespace App\Http\Requests\Attendance;

use App\Enums\EmployeeCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Ekspor hasil konversi: ?employee_category=casual|daily_worker. WAJIB untuk konversi kelompok "all" (satu file per
 * kategori); konversi Casual / Daily Worker boleh tanpa parameter (harus sama dengan kelompoknya bila diisi).
 */
class FingerprintExportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Kategori yang diekspor: casual atau daily_worker. */
            'employee_category' => ['nullable', Rule::in(EmployeeCategory::dailyWageValues())],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_category.in' => EmployeeCategory::DAILY_WAGE_INVALID_MESSAGE,
        ];
    }

    public function category(): ?EmployeeCategory
    {
        return EmployeeCategory::tryFrom((string) $this->validated('employee_category'));
    }
}
