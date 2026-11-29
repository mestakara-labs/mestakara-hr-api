<?php

namespace App\Http\Requests\Attendance;

/**
 * Ringkasan daftar hadir: ?period=YYYY-MM&employee_category=casual|daily_worker
 * (Karyawan Tetap & PKWT tidak punya daftar hadir = 422).
 */
class AttendanceSummaryRequest extends AttendancePeriodRequest
{
    protected bool $requiresCategory = true;

    protected bool $dailyWageOnly = true;
}
