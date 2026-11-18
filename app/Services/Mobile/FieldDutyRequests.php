<?php

namespace App\Services\Mobile;

use App\Models\AttendanceEvent;
use App\Models\Employee;

/**
 * Absen DINAS LUAR → pengajuan untuk atasan & Admin SDM (tahap 2, API-MOBILE.md "Perbedaan dari PRD" no. 1).
 * Absen dinas luar menunggu persetujuan (tinjauan "awaiting_supervisor") dan belum masuk rekap harian sampai diverifikasi.
 */
class FieldDutyRequests
{
    /** Buat / lengkapi pengajuan dinas luar dari absen ini. */
    public function fromEvent(AttendanceEvent $event, Employee $employee): void
    {
        // Pengajuan dibuat oleh layanan mandiri (Bagian F).
    }
}
