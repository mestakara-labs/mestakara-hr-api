<?php

namespace App\Models;

use App\Enums\Mood;
use App\Enums\WellbeingNoteStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Satu curhat (tabel wellbeing_notes). Isi hanya untuk Admin SDM (mood.lihat), tidak pernah ke atasan.
 * id = UUID ACAK (v4) supaya urutan id tidak membocorkan waktu kirim curhat anonim. Tidak ada created_at.
 */
#[Fillable([
    'attendance_event_id', 'employee_id', 'sub_unit_id', 'event_type', 'mood', 'text', 'tags', 'is_anonymous',
    'received_date', 'received_part_of_day', 'received_at', 'status', 'follow_up_owner_id', 'follow_up_note', 'due_at',
    'anonymized_at',
])]
class WellbeingNote extends Model
{
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected static function booted(): void
    {
        static::creating(function (self $note) {
            $note->id ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'mood' => Mood::class,
            'tags' => 'array',
            'is_anonymous' => 'boolean',
            'received_date' => 'date',
            'received_at' => 'datetime',
            'status' => WellbeingNoteStatus::class,
            'due_at' => 'datetime',
            'anonymized_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function subUnit(): BelongsTo
    {
        return $this->belongsTo(SubUnit::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(AttendanceEvent::class, 'attendance_event_id');
    }

    public function followUpOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'follow_up_owner_id');
    }

    public function accessLogs(): HasMany
    {
        return $this->hasMany(WellbeingNoteAccessLog::class);
    }

    /** Tanggal terima disimpan "YYYY-MM-DD" tanpa jam (rentang tanggal tepat di semua database). */
    public function setReceivedDateAttribute(mixed $value): void
    {
        $this->attributes['received_date'] = $value === null ? null : Carbon::parse($value)->toDateString();
    }

    /** Bagian hari dari jam dinding: pagi 04–10, siang 11–14, sore 15–17, malam selain itu. */
    public static function partOfDay(int $hour): string
    {
        return match (true) {
            $hour >= 4 && $hour < 11 => 'pagi',
            $hour >= 11 && $hour < 15 => 'siang',
            $hour >= 15 && $hour < 18 => 'sore',
            default => 'malam',
        };
    }
}
