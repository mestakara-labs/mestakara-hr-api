<?php

namespace App\Http\Requests\Attendance;

use App\Enums\FingerprintEmployeeGroup;
use Illuminate\Validation\Rule;

/**
 * Riwayat Konversi Finger Print: ?period=YYYY-MM&employee_category=casual|daily_worker|all&page=.
 * employee_category OPSIONAL: kosong = semua kelompok; selain itu = konversi berkelompok itu saja.
 */
class FingerprintConversionPeriodRequest extends AttendancePeriodRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Kelompok: casual, daily_worker, atau all. Kosong = semua kelompok. */
            'employee_category' => ['nullable', Rule::enum(FingerprintEmployeeGroup::class)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'employee_category.enum' => FingerprintEmployeeGroup::INVALID_MESSAGE,
        ];
    }

    /** null = semua kelompok. */
    public function optionalGroup(): ?FingerprintEmployeeGroup
    {
        return FingerprintEmployeeGroup::tryFrom((string) $this->validated('employee_category'));
    }
}
