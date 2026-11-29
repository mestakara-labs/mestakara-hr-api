<?php

namespace App\Http\Requests\Attendance;

/**
 * Periode + kategori karyawan: ?period=YYYY-MM&employee_category=casual|daily_worker|permanent_pkwt
 * (status & riwayat unggahan).
 */
class AttendanceCategoryRequest extends AttendancePeriodRequest
{
    protected bool $requiresCategory = true;
}
