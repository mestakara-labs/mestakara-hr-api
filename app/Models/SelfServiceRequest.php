<?php

namespace App\Models;

use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Satu pengajuan layanan mandiri (izin, cuti, lembur, dinas luar). Lihat App\Services\SelfService.
 * Perubahan oleh Admin SDM (verifikasi / tolak) dicatat manual di log audit (entitas "pengajuan").
 */
#[Fillable([
    'number', 'batch_id', 'type', 'employee_id', 'user_id', 'submitted_by_employee_id', 'leave_type_id', 'start_date', 'end_date', 'all_day', 'start_time', 'end_time',
    'duration_days', 'duration_hours', 'reason', 'substitute_employee_id', 'phone', 'attendance_event_id', 'clock_out_event_id',
    'details', 'status', 'submitted_at', 'supervisor_decision', 'supervisor_decided_by', 'supervisor_decided_at',
    'supervisor_reason', 'supervisor_note', 'supervisor_reminded_at', 'hr_decided_by', 'hr_decided_at', 'hr_note',
    'reject_reason_code', 'reject_reason', 'note_for_employee', 'cancelled_at', 'overtime_entry_id',
    'approved_start_time', 'approved_end_time', 'approved_minutes', 'approved_description', 'requested_cost', 'approved_cost', 'hourly_rate',
    'adjustment_reason', 'adjusted_by', 'adjusted_at',
])]
class SelfServiceRequest extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'type' => SelfServiceType::class,
            'status' => SelfServiceStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'all_day' => 'boolean',
            'duration_days' => 'float',
            'duration_hours' => 'float',
            'details' => 'array',
            'submitted_at' => 'datetime',
            'supervisor_decided_at' => 'datetime',
            'supervisor_reminded_at' => 'datetime',
            'hr_decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'approved_minutes' => 'integer',
            'requested_cost' => 'integer',
            'approved_cost' => 'integer',
            'hourly_rate' => 'integer',
            'adjusted_at' => 'datetime',
        ];
    }

    /** Tanggal disimpan "YYYY-MM-DD" tanpa jam (rentang tanggal tepat di semua database). */
    public function setStartDateAttribute(mixed $value): void
    {
        $this->attributes['start_date'] = Carbon::parse($value)->toDateString();
    }

    public function setEndDateAttribute(mixed $value): void
    {
        $this->attributes['end_date'] = Carbon::parse($value)->toDateString();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Karyawan yang mengajukan (lembur kolektif: Mandor yang mengajukan untuk bawahannya; selain itu = employee). */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'submitted_by_employee_id');
    }

    /** Id karyawan pengaju: submitted_by_employee_id, atau karyawan itu sendiri untuk data lama. */
    public function submitterId(): string
    {
        return $this->submitted_by_employee_id ?? $this->employee_id;
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function substitute(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'substitute_employee_id');
    }

    public function supervisorDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_decided_by');
    }

    public function hrDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_decided_by');
    }

    /** Superadmin yang menyesuaikan jam lembur yang disetujui. */
    public function adjuster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }

    public function clockInEvent(): BelongsTo
    {
        return $this->belongsTo(AttendanceEvent::class, 'attendance_event_id');
    }

    public function clockOutEvent(): BelongsTo
    {
        return $this->belongsTo(AttendanceEvent::class, 'clock_out_event_id');
    }

    /** Lembur hasil persetujuan, termasuk yang sudah diganti data dari sumber lain (OvertimeEntry::isReplaced). */
    public function overtimeEntry(): BelongsTo
    {
        return $this->belongsTo(OvertimeEntry::class)->withoutGlobalScope(OvertimeEntry::ACTIVE_SCOPE);
    }

    public function files(): BelongsToMany
    {
        return $this->belongsToMany(File::class, 'self_service_request_files');
    }

    /** Ringkasan satu baris, mis. "Cuti Tahunan · 3 hari", "Lembur · 2 jam". */
    public function summary(): string
    {
        $name = $this->leaveType?->name ?? $this->type->label();
        $amount = match (true) {
            $this->type === SelfServiceType::FieldDuty => (string) ($this->details['destination'] ?? ''),
            $this->type === SelfServiceType::Overtime || ! $this->all_day => self::number($this->duration_hours).' jam',
            default => self::number($this->duration_days).' hari',
        };

        return $amount === '' ? $name : "{$name} · {$amount}";
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }
}
