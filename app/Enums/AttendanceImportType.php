<?php

namespace App\Enums;

/** Jenis file Excel yang diunggah (attendance_import_batches.import_type). */
enum AttendanceImportType: string
{
    use HasValues;

    case AttendanceList = 'daftar_hadir';
    case RegularOvertime = 'lembur_reguler';
    case DailyWorkerOvertime = 'lembur_dw';

    /** Nama jenis unggahan, mis. "Daftar Hadir". */
    public function label(): string
    {
        return match ($this) {
            self::AttendanceList => 'Daftar Hadir',
            self::RegularOvertime => 'Lembur Reguler',
            self::DailyWorkerOvertime => 'Lembur DW',
        };
    }
}
