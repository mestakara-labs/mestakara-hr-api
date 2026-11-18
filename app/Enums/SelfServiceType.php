<?php

namespace App\Enums;

/** Jenis pengajuan layanan mandiri (self_service_requests.type). */
enum SelfServiceType: string
{
    use HasValues;

    case Permit = 'permit';
    case Leave = 'leave';
    case Overtime = 'overtime';
    case FieldDuty = 'field_duty';

    public function label(): string
    {
        return match ($this) {
            self::Permit => 'Izin',
            self::Leave => 'Cuti',
            self::Overtime => 'Lembur',
            self::FieldDuty => 'Dinas Luar',
        };
    }
}
