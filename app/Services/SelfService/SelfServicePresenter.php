<?php

namespace App\Services\SelfService;

use App\Enums\Ability;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Models\Employee;
use App\Models\File;
use App\Models\OvertimeEntry;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Models\User;
use App\Services\Attendance\DwPay;
use App\Services\Employee\EmployeeIdentity;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\SupervisorTree;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * Bentuk JSON pengajuan:
 *   mobileRequest()  aplikasi karyawan (mock_leave.dart leaveRequest())
 *   approval()       aplikasi atasan (mock_approval.dart)
 *   webItem()        daftar Verifikasi Pengajuan (web)
 *   webDetail()      detail Verifikasi Pengajuan (web)
 */
class SelfServicePresenter
{
    public const RELATIONS = ['employee', 'submitter', 'leaveType', 'substitute', 'supervisorDecider.employee', 'hrDecider', 'files', 'clockInEvent', 'clockOutEvent'];

    public function __construct(
        private EmployeeContext $context,
        private SupervisorTree $tree,
        private LeaveStats $stats,
    ) {}

    /** Pengajuan untuk karyawan pemiliknya. status: pending | approved | rejected | cancelled; stage = status rinci. */
    public function mobileRequest(SelfServiceRequest $request): array
    {
        $request->loadMissing(self::RELATIONS);
        $finalDecider = $request->hr_decided_at !== null ? $request->hrDecider : $request->supervisorDecider;

        return [
            'id' => $request->id,
            'number' => $request->number,
            'user_id' => $request->user_id,
            'kind' => $request->type->value,
            'leave_type_id' => $request->leave_type_id,
            'type' => $request->leaveType?->name ?? $request->type->label(),
            'start_date' => $request->start_date->toDateString(),
            'end_date' => $request->end_date->toDateString(),
            'all_day' => $request->all_day,
            'start_time' => self::time($request->start_time),
            'end_time' => self::time($request->end_time),
            'duration_days' => $request->duration_days,
            'duration_hours' => $request->duration_hours,
            'reason' => $request->reason,
            'status' => $request->status->forEmployee(),
            'stage' => $request->status->value,
            'submitted_at' => LocalTime::isoInstant($request->submitted_at),
            'substitute_name' => $request->substitute?->name,
            'phone' => $request->phone,
            'attachment_name' => $request->files->first()?->original_name,
            'decided_by' => $finalDecider === null ? null : ($finalDecider->employee?->name ?? $finalDecider->name),
            'decided_at' => LocalTime::isoInstant($request->hr_decided_at ?? $request->supervisor_decided_at),
            'reject_reason' => $request->status === SelfServiceStatus::Rejected ? ($request->reject_reason ?? $request->supervisor_reason) : null,
            'note_for_employee' => $request->note_for_employee,
            'field_duty' => $request->type === SelfServiceType::FieldDuty ? $request->details : null,
            // Lembur (desain mobile 28 Nov): kiriman, pengaju, dan jam/uraian yang disetujui Superadmin.
            'overtime' => $request->type === SelfServiceType::Overtime ? self::overtime($request) : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function overtime(SelfServiceRequest $request): array
    {
        $approved = $request->status === SelfServiceStatus::Approved;
        $minutes = $approved ? ($request->approved_minutes ?? (int) round($request->duration_hours * 60)) : null;
        $submitter = $request->submitter ?? $request->employee;

        return [
            'batch_id' => $request->batch_id ?? $request->id,
            'batch_size' => $request->batch_id === null ? 1 : SelfServiceRequest::query()->where('batch_id', $request->batch_id)->where('status', '!=', SelfServiceStatus::Cancelled->value)->count(),
            'submitted_by' => ['employee_id' => $submitter->id, 'name' => $submitter->name],
            'type' => OvertimeBatchPresenter::typeLabel($request->details['overtime_type'] ?? null),
            'approved_start_time' => $approved ? self::time($request->approved_start_time ?? $request->start_time) : null,
            'approved_end_time' => $approved ? self::time($request->approved_end_time ?? $request->end_time) : null,
            'approved_minutes' => $minutes,
            'approved_description' => $approved ? ($request->approved_description ?? $request->reason) : null,
            'is_adjusted' => $request->adjusted_at !== null,
            'adjustment_reason' => $request->adjustment_reason,
        ];
    }

    /** Pengajuan bawahan untuk atasan. request.status dari sisi atasan: pending (belum diputuskan) | approved | rejected. */
    public function approval(SelfServiceRequest $request, bool $withDetail = false): array
    {
        $request->loadMissing(self::RELATIONS);
        $main = $this->context->mainAssignment($request->employee);
        $file = $request->files->first();

        $payload = [
            'id' => $request->id,
            'employee' => [
                'id' => $request->employee->id,
                'name' => $request->employee->name,
                'position_name' => $main?->position?->title,
                'nik' => $request->employee->nik ?? $request->employee->registration_number,
                'sub_unit_name' => $main?->subUnit?->name,
            ],
            'request' => [...$this->mobileRequest($request), 'status' => self::supervisorStatus($request)],
            'attachment_url' => $file === null ? null : "/api/v1/mobile/approvals/{$request->id}/attachments/{$file->id}",
            'attachment_size' => $file === null ? null : self::size($file->size_bytes),
        ];

        if ($withDetail && in_array($request->type, [SelfServiceType::Leave, SelfServiceType::Permit], true) && $request->all_day) {
            $availability = $this->stats->teamAvailability($request);
            $payload['team_availability'] = array_map(fn (array $day) => ['date' => $day['date'], 'present' => $day['present'], 'total' => $day['total']], $availability);
            $others = collect($availability)->flatMap(fn (array $day) => $day['absent_names'])->reject(fn (string $name) => $name === $request->employee->name)->unique();
            $payload['team_note'] = $others->isEmpty() ? null : $others->implode(', ').' juga tidak hadir pada sebagian tanggal ini.';
            $payload['leave_accumulation'] = $this->stats->accumulation([$request->employee_id], $request->start_date->year)[$request->employee_id];
        }

        return $payload;
    }

    public static function supervisorStatus(SelfServiceRequest $request): string
    {
        return match (true) {
            $request->status === SelfServiceStatus::Cancelled => 'cancelled',
            $request->status === SelfServiceStatus::PendingSupervisor => 'pending',
            $request->supervisor_decision === 'rejected' => 'rejected',
            $request->supervisor_decision === 'approved' => 'approved',
            default => $request->status->forEmployee(),
        };
    }

    /** Baris daftar Verifikasi Pengajuan (web). */
    public function webItem(SelfServiceRequest $request): array
    {
        $request->loadMissing(self::RELATIONS);
        $file = $request->files->first();

        return [
            'id' => $request->id,
            'number' => $request->number,
            'type' => $request->type->value,
            // Bentuk seragam desain v2 (Bagian A) pada tanggal mulai pengajuan.
            'employee' => EmployeeIdentity::of($request->employee, $request->start_date),
            'summary' => $request->summary(),
            'date_range' => ['start' => $request->start_date->toDateString(), 'end' => $request->end_date->toDateString()],
            'time_range' => $request->all_day || $request->start_time === null ? null : ['start' => self::time($request->start_time), 'end' => self::time($request->end_time)],
            'submitted_at' => LocalTime::isoInstant($request->submitted_at),
            'duration' => self::duration($request),
            'supervisor' => $this->supervisorOf($request),
            'attachments_count' => $request->files->count(),
            'attachment_label' => $file?->original_name,
            'status' => $request->status->value,
        ];
    }

    /**
     * Lama pengajuan untuk kolom Durasi: hari = nilai yang tercatat saat diajukan (hari kerja menurut jadwal untuk jenis
     * berunit hari kerja), izin per jam = { days: 0, hours: N }.
     *
     * @return array{days: int|float, hours: int|float|null}
     */
    public static function duration(SelfServiceRequest $request): array
    {
        $number = fn (float $value) => floor($value) === $value ? (int) $value : $value;
        if (! $request->all_day && $request->start_time !== null) {
            return ['days' => 0, 'hours' => $number((float) $request->duration_hours)];
        }

        return [
            'days' => $number((float) ($request->duration_days ?? $request->start_date->diffInDays($request->end_date) + 1)),
            'hours' => null,
        ];
    }

    /** Detail Verifikasi Pengajuan (web). Perkiraan upah lembur hanya untuk pemilik upah.kelola. */
    public function webDetail(SelfServiceRequest $request, User $viewer): array
    {
        $request->loadMissing(self::RELATIONS);
        $main = $this->context->mainAssignment($request->employee, $request->start_date);
        $isLeave = in_array($request->type, [SelfServiceType::Leave, SelfServiceType::Permit], true);

        return [
            ...$this->webItem($request),
            'employee_detail' => [
                'nik' => $request->employee->nik,
                'registration_number' => $request->employee->registration_number,
                'employment_status' => $request->employee->employment_status,
                'sub_unit_name' => $main?->subUnit?->name,
            ],
            'details' => $this->details($request),
            'description' => $request->reason,
            'attachments' => $request->files->map(fn (File $file) => [
                'id' => $file->id,
                'name' => $file->original_name,
                'size' => $file->size_bytes,
                'url' => config('hr.file_url_prefix')."/leave-requests/{$request->id}/attachments/{$file->id}",
            ])->values(),
            'timeline' => $this->timeline($request),
            'checks' => $this->checks($request),
            'team_availability' => $isLeave && $request->all_day ? $this->stats->teamAvailability($request) : null,
            'leave_accumulation' => $isLeave ? [
                'year' => $request->start_date->year,
                'items' => array_map(fn (array $row) => ['name' => $row['name'], 'days' => $row['days'], 'hours' => $row['hours']],
                    $this->stats->accumulation([$request->employee_id], $request->start_date->year)[$request->employee_id]['by_type']),
                'this_request_days' => $request->duration_days,
            ] : null,
            'overtime_recap' => $request->type === SelfServiceType::Overtime ? $this->overtimeRecap($request, $viewer->hasAbility(Ability::PayrollManage)) : null,
            'field_duty_location' => $request->type === SelfServiceType::FieldDuty && $request->clockInEvent !== null ? [
                'latitude' => $request->clockInEvent->latitude,
                'longitude' => $request->clockInEvent->longitude,
                'accuracy_m' => $request->clockInEvent->accuracy_m,
                'address' => null,
            ] : null,
        ];
    }

    /** @return array{name: string, decision: ?string, decided_at: ?string}|null */
    public function supervisorOf(SelfServiceRequest $request): ?array
    {
        if ($request->supervisor_decided_by !== null) {
            $decider = $request->supervisorDecider;

            return [
                'name' => $decider?->employee?->name ?? $decider?->name ?? '-',
                'decision' => $request->supervisor_decision,
                'decided_at' => $request->supervisor_decided_at?->toIso8601String(),
            ];
        }

        $ids = $this->tree->directSupervisorIdsOf($request->employee_id, $request->start_date);

        return $ids === [] ? null : ['name' => Employee::query()->whereKey($ids)->orderBy('name')->pluck('name')->implode(', '), 'decision' => null, 'decided_at' => null];
    }

    /** @return list<array{label: string, value: string}> */
    private function details(SelfServiceRequest $request): array
    {
        $rows = match ($request->type) {
            SelfServiceType::Leave, SelfServiceType::Permit => [
                ['Jenis', $request->leaveType?->name],
                ['Tanggal', $this->dateRangeText($request)],
                ['Durasi', $request->all_day ? SelfServiceRequest::number($request->duration_days).' hari'.($request->leaveType?->unit === 'workday' ? ' kerja (dari jadwal)' : '') : self::time($request->start_time).'–'.self::time($request->end_time).' ('.SelfServiceRequest::number($request->duration_hours).' jam)'],
                ['Kode kehadiran', $request->leaveType?->attendance_code],
                ['Pengganti', $request->substitute?->name],
                ['No. HP', $request->phone],
            ],
            SelfServiceType::Overtime => [
                ['Tanggal', $request->start_date->translatedFormat('d M Y')],
                ['Jam', self::time($request->start_time).'–'.self::time($request->end_time)],
                ['Durasi', SelfServiceRequest::number($request->duration_hours).' jam'],
                ['Jenis', ($request->details['overtime_type'] ?? 'reguler') === 'dw' ? 'Lembur DW' : 'Reguler'],
                ['Shift hari itu', $this->shiftText($request)],
            ],
            SelfServiceType::FieldDuty => [
                ['Tanggal', $request->start_date->translatedFormat('d M Y')],
                ['Tujuan', $request->details['destination'] ?? null],
                ['Agenda', $request->details['agenda'] ?? null],
                ['Pihak ditemui', $request->details['party'] ?? null],
                ['Estimasi selesai', $request->details['estimated_end'] ?? null],
                ['No. surat tugas', $request->details['letter_number'] ?? null],
                ['Absen masuk', $request->clockInEvent === null ? null : $request->clockInEvent->occurred_at->format('H:i').' (GPS ±'.($request->clockInEvent->accuracy_m ?? '-').' m)'],
                ['Absen pulang', $request->clockOutEvent?->occurred_at->format('H:i')],
            ],
        };

        return array_values(array_map(fn (array $row) => ['label' => $row[0], 'value' => (string) $row[1]],
            array_filter($rows, fn (array $row) => $row[1] !== null && $row[1] !== '')));
    }

    /** @return list<array{step: string, actor_name: ?string, at: ?string, note: ?string, state: string}> */
    public function timeline(SelfServiceRequest $request): array
    {
        $supervisorRejected = $request->supervisor_decision === 'rejected';
        $hrDone = $request->hr_decided_at !== null;
        $cancelled = $request->status === SelfServiceStatus::Cancelled;

        return [
            ['step' => 'Diajukan', 'actor_name' => $request->employee->name, 'at' => $request->submitted_at->toIso8601String(), 'note' => null, 'state' => 'done'],
            [
                'step' => 'Persetujuan atasan',
                'actor_name' => $this->supervisorOf($request)['name'] ?? null,
                'at' => $request->supervisor_decided_at?->toIso8601String(),
                'note' => $request->supervisor_reason ?? $request->supervisor_note,
                'state' => match (true) {
                    $supervisorRejected => 'rejected',
                    $request->supervisor_decision === 'approved' => 'done',
                    $cancelled || $hrDone => 'todo',
                    default => 'now',
                },
            ],
            [
                'step' => 'Verifikasi Superadmin',
                'actor_name' => $request->hrDecider?->name,
                'at' => $request->hr_decided_at?->toIso8601String(),
                'note' => $request->reject_reason ?? $request->hr_note,
                'state' => match (true) {
                    $hrDone && $request->status === SelfServiceStatus::Rejected => 'rejected',
                    $hrDone => 'done',
                    $request->status === SelfServiceStatus::PendingHr => 'now',
                    default => 'todo',
                },
            ],
        ];
    }

    /** @return list<array{ok: bool, message: string}> */
    private function checks(SelfServiceRequest $request): array
    {
        $settings = SelfServiceSetting::current();
        $checks = [];
        $notice = (int) LocalTime::wallClockOf($request->submitted_at)->startOfDay()->diffInDays($request->start_date, false);

        if ($request->type === SelfServiceType::Leave) {
            $checks[] = ['ok' => $notice >= $settings->leave_min_notice_days, 'message' => "Diajukan H-{$notice} (batas minimal H-{$settings->leave_min_notice_days})."];
        }
        if ($request->type === SelfServiceType::Overtime) {
            $after = -$notice;
            $checks[] = ['ok' => $after <= $settings->overtime_record_max_days_after, 'message' => "Dicatat H+{$after} (batas H+{$settings->overtime_record_max_days_after})."];
        }
        if ($request->leaveType !== null && $request->leaveType->requiresAttachment($request->duration_days)) {
            $checks[] = ['ok' => $request->files->isNotEmpty(), 'message' => $request->files->isNotEmpty() ? 'Lampiran wajib sudah ada.' : 'Lampiran wajib belum ada.'];
        }
        $checks[] = ['ok' => $settings->allowsEmploymentStatus($request->employee->employment_status), 'message' => "Status kepegawaian: {$request->employee->employment_status}."];

        return $checks;
    }

    private function overtimeRecap(SelfServiceRequest $request, bool $withPay): array
    {
        $month = $request->start_date->copy()->startOfMonth();
        $entries = OvertimeEntry::query()
            ->where('employee_id', $request->employee_id)
            ->whereDateBetween('date', $month->toDateString(), $month->copy()->endOfMonth()->toDateString())
            ->get();
        $weekStart = $request->start_date->copy()->startOfWeek();
        $weekMinutes = $entries->filter(fn (OvertimeEntry $entry) => $entry->date->betweenIncluded($weekStart, $weekStart->copy()->endOfWeek()))->sum('duration_minutes');
        $estimated = null;
        if ($withPay) {
            $scheme = $request->employee->load('wageSchemes')->wageSchemeOn($request->start_date);
            $estimated = $scheme === null ? null : DwPay::make()->payForEntries($scheme, [
                ...$entries->map(fn (OvertimeEntry $entry) => ['date' => $entry->date->toDateString(), 'duration_minutes' => $entry->duration_minutes])->all(),
                ['date' => $request->start_date->toDateString(), 'duration_minutes' => (int) round($request->duration_hours * 60)],
            ]);
        }

        return [
            'month_label' => $month->translatedFormat('F Y'),
            'total_hours' => round($entries->sum('duration_minutes') / 60, 2),
            'count' => $entries->count(),
            'week_hours' => round($weekMinutes / 60, 2),
            'estimated_pay' => $estimated,
        ];
    }

    private function shiftText(SelfServiceRequest $request): ?string
    {
        $schedule = Schedule::query()->with('shift')->where('employee_id', $request->employee_id)->whereDate('work_date', $request->start_date->toDateString())->first();

        return $schedule?->shift === null ? 'Libur / tanpa jadwal' : "{$schedule->shift->name} {$schedule->planned_start->format('H:i')}–{$schedule->planned_end->format('H:i')}";
    }

    private function dateRangeText(SelfServiceRequest $request): string
    {
        return $request->start_date->equalTo($request->end_date)
            ? $request->start_date->translatedFormat('d M Y')
            : $request->start_date->translatedFormat('d M Y').' – '.$request->end_date->translatedFormat('d M Y');
    }

    public static function time(?string $value): ?string
    {
        return $value === null ? null : substr($value, 0, 5);
    }

    public static function size(?int $bytes): ?string
    {
        if ($bytes === null) {
            return null;
        }

        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }

    public static function date(Carbon $date): string
    {
        return $date->toDateString();
    }
}
