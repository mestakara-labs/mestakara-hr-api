<?php

namespace App\Enums;

/**
 * Hasil menulis satu hari absensi lewat AttendanceDayService.
 * Riwayat perubahan tidak disimpan; nilai ini hanya hasil satu penulisan (lihat AttendanceDayService).
 */
enum AttendanceWriteOutcome: string
{
    use HasValues;

    case Created = 'Dibuat';
    case Updated = 'Diubah';
    /** Hari dikosongkan (baris absensi dihapus) */
    case Deleted = 'Dihapus';
    /** Isinya sama dengan yang tersimpan */
    case Unchanged = 'Tidak Berubah';
    /** Tanggal itu bersumber lebih kuat dan isinya berbeda: TIDAK ditimpa */
    case Conflict = 'Konflik';
    /** Periode upahnya sudah dikunci */
    case Locked = 'Dikunci';
}
