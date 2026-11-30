<?php

namespace App\Enums;

/**
 * Sumber data satu hari absensi (attendance_days.source). Kalau dua sumber berbeda untuk tanggal yang sama,
 * yang PRIORITASNYA lebih tinggi menang:  manual (koreksi admin) > mobile = supervisor > import_excel = finger_print.
 * import_excel & finger_print SETARA: yang terakhir ditulis berlaku (saling menggantikan).
 */
enum AttendanceSource: string
{
    use HasValues;

    case ImportExcel = 'import_excel';
    case Mobile = 'mobile';
    /** Absen oleh atasan untuk bawahan dari aplikasi mobile (prioritas sama dengan mobile). */
    case Supervisor = 'supervisor';
    case Manual = 'manual';
    /** Konversi file mesin finger print (Kehadiran › Konversi Finger Print). */
    case FingerPrint = 'finger_print';

    /** Angka prioritas: makin besar makin kuat. */
    public function priority(): int
    {
        return match ($this) {
            self::ImportExcel, self::FingerPrint => 1,
            self::Mobile, self::Supervisor => 2,
            self::Manual => 3,
        };
    }
}
