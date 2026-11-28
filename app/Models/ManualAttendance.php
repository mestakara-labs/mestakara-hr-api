<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Absen manual oleh atasan / admin web (tabel manual_attendances). Ditulis ke attendance_days lewat
 * App\Services\Attendance\ManualAttendanceService (sumber "manual"). Log audit dicatat manual oleh service
 * (dibuat, dibatalkan), bukan lewat trait Auditable.
 */
#[Fillable([
    'employee_id', 'date', 'mode', 'work_group_id', 'clock_type', 'clock_in', 'clock_out', 'location_mode',
    'attendance_location_id', 'field_duty_place', 'latitude', 'longitude', 'accuracy_m', 'reason', 'note', 'attachment_file_id', 'created_by',
    'cancelled_at', 'cancelled_by', 'cancel_reason',
])]
class ManualAttendance extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'cancelled_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'integer',
        ];
    }

    /** Tanggal disimpan "YYYY-MM-DD" tanpa jam supaya rentang tanggal tepat di semua database. */
    public function setDateAttribute(mixed $value): void
    {
        $this->attributes['date'] = $value === null ? null : Carbon::parse($value)->toDateString();
    }

    /** @param  Builder<ManualAttendance>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'attendance_location_id');
    }

    public function workGroup(): BelongsTo
    {
        return $this->belongsTo(WorkGroup::class);
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(File::class, 'attachment_file_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
