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
    /** Approval Lembur: disetujui apa adanya / disetujui dengan jam disesuaikan / ditolak. */
    case Approved = 'disetujui';
    case Adjusted = 'disesuaikan';
    case Rejected = 'ditolak';
    /** Absen manual dibatalkan / penerapan konversi finger print dibatalkan. */
    case Cancelled = 'dibatalkan';
    /** Konversi finger print diterapkan ke Daftar Hadir. */
    case Applied = 'diterapkan';
    /** Data rahasia dibuka / diunduh (Rekap Upah di aplikasi). */
    case Viewed = 'dilihat';
    case Downloaded = 'diunduh';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $action) => $action->value, self::cases());
    }
}
