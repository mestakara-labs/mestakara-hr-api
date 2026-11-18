<?php

namespace App\Enums;

/** Tanda absen mobile, dihitung server saat absen diterima (attendance_event_reviews.flags). */
enum AttendanceFlag: string
{
    use HasValues;

    /** Absen sendiri di luar semua lokasi regu: (jarak - akurasi) > radius. */
    case OutsideArea = 'outside_area';
    /** Dibuat saat HP offline: waktu absen memakai jam HP. */
    case Offline = 'offline';
    /** Dicatat atasan untuk bawahan (lokasi = GPS atasan, tanpa cek area). */
    case BySupervisor = 'by_supervisor';
    /** Absen dinas luar (tahap 2), menunggu persetujuan atasan. */
    case FieldDuty = 'field_duty';
    /** Ditolak karena periode upah sudah dikunci; disimpan untuk diarahkan ke koreksi manual. */
    case RejectedPeriodLocked = 'rejected_period_locked';

    public function label(): string
    {
        return match ($this) {
            self::OutsideArea => 'Di luar area',
            self::Offline => 'Offline',
            self::BySupervisor => 'Oleh atasan',
            self::FieldDuty => 'Dinas luar',
            self::RejectedPeriodLocked => 'Ditolak: periode dikunci',
        };
    }
}
