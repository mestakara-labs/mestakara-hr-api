<?php

namespace App\Enums;

/**
 * Status tinjauan Absen Bertanda (attendance_event_reviews.status):
 *   pending              Perlu Ditinjau
 *   reviewed             Diterima admin
 *   corrected            otomatis: hari itu dikoreksi manual setelah absen ini diterima
 *   needs_correction     Arahkan Koreksi (otomatis untuk ditolak karena periode dikunci)
 *   awaiting_supervisor  dinas luar yang belum diputuskan atasan / Admin SDM (tahap 2)
 */
enum AttendanceReviewStatus: string
{
    use HasValues;

    case Pending = 'pending';
    case Reviewed = 'reviewed';
    case Corrected = 'corrected';
    case NeedsCorrection = 'needs_correction';
    case AwaitingSupervisor = 'awaiting_supervisor';
}
