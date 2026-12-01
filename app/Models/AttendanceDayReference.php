<?php

namespace App\Models;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * REFERENSI satu hari absensi (tabel attendance_day_references): isi lama yang diganti data dari SUMBER LAIN.
 * Yang berlaku selalu data terakhir di attendance_days; referensi hanya untuk dibandingkan admin dan tidak dihitung
 * di rekap, upah, target DW, maupun template. Satu referensi per (karyawan, tanggal, sumber lama).
 * Ditulis oleh App\Services\Attendance\AttendanceDayService.
 */
#[Fillable([
    'employee_id', 'date', 'source', 'status_code', 'values', 'recorded_by', 'recorded_at', 'import_batch_id',
    'fingerprint_conversion_id', 'replaced_by_source', 'replaced_by_import_batch_id', 'replaced_by_conversion_id',
    'replaced_by', 'replaced_at',
])]
class AttendanceDayReference extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'source' => AttendanceSource::class,
            'status_code' => AttendanceCode::class,
            'values' => 'array',
            'recorded_at' => 'datetime',
            'replaced_by_source' => AttendanceSource::class,
            'replaced_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Akun yang menyimpan data lama itu. */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
