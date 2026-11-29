<?php

namespace App\Http\Requests\Attendance;

use App\Enums\AttendanceImportType;

/**
 * Unduh template: ?period=YYYY-MM&type=daftar_hadir|lembur_reguler|lembur_dw&employee_category=casual|daily_worker|permanent_pkwt (permanent_pkwt hanya lembur_reguler)
 */
class AttendanceTemplateRequest extends AttendancePeriodRequest
{
    protected ?array $types = [
        AttendanceImportType::AttendanceList,
        AttendanceImportType::RegularOvertime,
        AttendanceImportType::DailyWorkerOvertime,
    ];

    protected bool $requiresCategory = true;
}
