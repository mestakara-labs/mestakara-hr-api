<?php

namespace App\Enums;

/**
 * Status pengajuan: menunggu atasan → menunggu verifikasi Admin SDM → disetujui; atau ditolak (atasan / Admin SDM),
 * atau dibatalkan karyawan selama masih menunggu.
 */
enum SelfServiceStatus: string
{
    use HasValues;

    case PendingSupervisor = 'pending_supervisor';
    case PendingHr = 'pending_hr';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isPending(): bool
    {
        return $this === self::PendingSupervisor || $this === self::PendingHr;
    }

    /** Status untuk karyawan di aplikasi: pending | approved | rejected | cancelled. */
    public function forEmployee(): string
    {
        return $this->isPending() ? 'pending' : $this->value;
    }
}
