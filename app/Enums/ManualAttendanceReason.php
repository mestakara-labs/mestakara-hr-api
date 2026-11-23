<?php

namespace App\Enums;

/** Alasan absen manual oleh atasan / admin (manual_attendances.reason_code). "other" wajib disertai catatan. */
enum ManualAttendanceReason: string
{
    use HasValues;

    case DeviceBrokenLost = 'device_broken_lost';
    case NoDevice = 'no_device';
    case BadSignal = 'bad_signal';
    case Forgot = 'forgot';
    case AppError = 'app_error';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DeviceBrokenLost => 'HP rusak atau hilang',
            self::NoDevice => 'Tidak punya HP',
            self::BadSignal => 'Gangguan sinyal',
            self::Forgot => 'Lupa absen',
            self::AppError => 'Aplikasi bermasalah',
            self::Other => 'Lainnya',
        };
    }
}
