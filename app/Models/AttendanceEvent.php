<?php

namespace App\Models;

use App\Enums\AttendanceEventType;
use App\Enums\AttendanceMode;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * LOG MENTAH satu absen dari aplikasi mobile (tabel attendance_events). id = UUID dari HP (idempoten).
 * Tidak pernah diubah/dihapus. Hasil olahannya masuk ke attendance_days (sumber "mobile" / "supervisor").
 * Tinjauan Absen Bertanda disimpan terpisah di attendance_event_reviews.
 *
 * occurred_at & device_time = jam dinding unit (lihat App\Support\LocalTime). Online: waktu server; offline: jam HP.
 */
#[Fillable([
    'id', 'employee_id', 'event_type', 'work_date', 'status', 'reject_code', 'occurred_at', 'device_time', 'time_source',
    'is_offline', 'received_at', 'latitude', 'longitude', 'accuracy_m', 'attendance_location_id', 'distance_m',
    'effective_distance_m', 'photo_path', 'device_id', 'user_device_id', 'device_name', 'integrity', 'integrity_verdict',
    'schedule_id', 'is_valid', 'invalid_reason', 'recorded_by', 'mood', 'attendance_mode', 'field_duty',
])]
class AttendanceEvent extends Model
{
    use AppendOnly, HasUuids;

    /** Tabel ini hanya punya created_at. */
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'event_type' => AttendanceEventType::class,
            'work_date' => 'date',
            'occurred_at' => 'datetime',
            'device_time' => 'datetime',
            'received_at' => 'datetime',
            'is_offline' => 'boolean',
            'is_valid' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'integer',
            'distance_m' => 'integer',
            'effective_distance_m' => 'integer',
            'integrity' => 'array',
            'attendance_mode' => AttendanceMode::class,
            'field_duty' => 'array',
        ];
    }

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public function location(): BelongsTo
    {
        return $this->belongsTo(AttendanceLocation::class, 'attendance_location_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function review(): HasOne
    {
        return $this->hasOne(AttendanceEventReview::class);
    }

    /** Tanggal hari kerja disimpan "YYYY-MM-DD" tanpa jam supaya rentang tanggal (whereBetween) tepat di semua database. */
    public function setWorkDateAttribute(mixed $value): void
    {
        $this->attributes['work_date'] = $value === null ? null : Carbon::parse($value)->toDateString();
    }

    public function isFieldDuty(): bool
    {
        return $this->attendance_mode === AttendanceMode::FieldDuty;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }
}
