<?php

namespace App\Enums;

/** Mode absen (attendance_events.attendance_mode): Lokasi Kerja atau Dinas Luar (PRD DL-01). */
enum AttendanceMode: string
{
    use HasValues;

    case Regular = 'regular';
    case FieldDuty = 'field_duty';
}
