<?php

namespace App\Enums;

/**
 * Jenis kejadian di log audit (audit_logs.action).
 */
enum AuditAction: string
{
    case Created = 'dibuat';
    case Updated = 'diubah';
    case Deleted = 'dihapus';
    case Locked = 'dikunci';
    case Unlocked = 'dibuka';
    case Login = 'login';
    /** Unggah absensi / lembur / rekomendasi Lembur DW: satu entri ringkas per unggahan, bukan per sel. */
    case Uploaded = 'diunggah';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $action) => $action->value, self::cases());
    }
}
