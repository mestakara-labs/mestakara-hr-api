<?php

namespace App\Models;

use App\Enums\AttendanceReviewStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tinjauan satu absen bertanda (tabel attendance_event_reviews, kunci = attendance_event_id).
 * Tidak dicatat di log audit umum: cukup reviewed_by / reviewed_at di baris ini.
 */
#[Fillable(['attendance_event_id', 'flags', 'status', 'note', 'reviewed_by', 'reviewed_at'])]
class AttendanceEventReview extends Model
{
    protected $primaryKey = 'attendance_event_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'flags' => 'array',
            'status' => AttendanceReviewStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(AttendanceEvent::class, 'attendance_event_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
