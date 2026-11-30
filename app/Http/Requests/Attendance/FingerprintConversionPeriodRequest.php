<?php

namespace App\Http\Requests\Attendance;

/**
 * Riwayat Konversi Finger Print: ?period=YYYY-MM&employee_category=casual|daily_worker&page=.
 */
class FingerprintConversionPeriodRequest extends AttendancePeriodRequest
{
    protected bool $requiresCategory = true;

    protected bool $dailyWageOnly = true;

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
