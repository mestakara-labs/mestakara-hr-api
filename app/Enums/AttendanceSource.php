<?php

namespace App\Enums;

/**
 * Sumber data satu hari absensi (attendance_days.source). Tidak ada prioritas antarsumber (keputusan pemilik
 * 1 Des 2026): DATA TERAKHIR yang berlaku. Isi yang diganti data dari sumber lain disimpan sebagai referensi
 * (attendance_day_references, lihat App\Services\Attendance\AttendanceDayService).
 */
enum AttendanceSource: string
{
    use HasValues;

    case ImportExcel = 'import_excel';
    case Mobile = 'mobile';
    /** Absen oleh atasan untuk bawahan dari aplikasi mobile. */
    case Supervisor = 'supervisor';
    case Manual = 'manual';
    /** Konversi file mesin finger print (Kehadiran › Konversi Finger Print). */
    case FingerPrint = 'finger_print';
}
