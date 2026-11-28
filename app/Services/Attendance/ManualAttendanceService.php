<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Models\AttendanceDay;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\ManualAttendance;
use App\Models\PayrollPeriod;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Models\User;
use App\Models\WorkGroup;
use App\Models\WorkGroupMember;
use App\Services\Audit\AuditLogger;
use App\Services\Employee\EmployeeIdentity;
use App\Services\FileStorage;
use App\Services\Mobile\AreaCheck;
use App\Services\Mobile\DailyRecap;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\ShiftWindow;
use App\Support\LocalTime;
use App\Support\SubUnitAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ABSEN MANUAL OLEH ATASAN / ADMIN WEB (desain v2 Bagian E3).
 *
 * Hasilnya ditulis ke attendance_days lewat AttendanceDayService dengan sumber "manual" (tanda Manual di Rekap Daftar
 * Hadir). Jam yang SUDAH ADA (dari aplikasi / atasan) tidak ditimpa: admin hanya melengkapi sisi yang kosong.
 * Dibatalkan = attendance_days hari itu dihapus lalu dihitung ulang dari absen aplikasi (bila ada).
 *
 * Hari yang tidak bisa diisi (blocked_reason / skip_reason):
 *   period_locked     periode upah tanggal itu sudah dikunci (422 untuk seluruh permintaan)
 *   on_leave          hari itu izin / sakit / cuti (attendance_days I/S/C atau pengajuan disetujui)
 *   already_complete  jam masuk & pulang sudah lengkap
 */
class ManualAttendanceService
{
    public function __construct(
        private AttendanceDayService $days,
        private DailyRecap $recap,
        private EmployeeContext $context,
        private AreaCheck $area,
        private FileStorage $files,
    ) {}

    /**
     * Isi panel form Per Karyawan.
     *
     * @return array<string, mixed>
     */
    public function context(Employee $employee, string $date): array
    {
        $day = $this->dayOf($employee->id, $date);

        return [
            'employee' => [
                ...EmployeeIdentity::of($employee, $date),
                'supervisor_name' => $this->context->supervisorName($employee, Carbon::parse($date)),
            ],
            'shift' => $this->shiftPayload($this->scheduleOf($employee->id, $date)),
            'work_group_locations' => $this->area->locationsOf($employee->id, $date)
                ->map(fn (AttendanceLocation $location) => ['id' => $location->id, 'name' => $location->name])->values()->all(),
            'existing' => $day === null ? null : [
                'clock_in' => $day->clock_in_at?->format('H:i'),
                'clock_out' => $day->clock_out_at?->format('H:i'),
                'source' => $day->source->value,
            ],
            'blocked_reason' => $this->blockedReason($employee->id, $date, $day),
        ];
    }

    /**
     * Isi tabel Per Regu: anggota aktif regu pada tanggal itu.
     *
     * @return array<string, mixed>
     */
    public function groupPreview(WorkGroup $group, string $date): array
    {
        $members = $group->members()
            ->with(['employee' => fn ($query) => $query->with(EmployeeIdentity::RELATIONS)])
            ->get()
            ->filter(fn (WorkGroupMember $member) => $member->isActiveOn($date) && $member->employee !== null)
            ->sortBy(fn (WorkGroupMember $member) => $member->employee->name)
            ->values();
        $locked = PayrollPeriod::isLockedOn($date);
        $schedule = $members->map(fn (WorkGroupMember $member) => $this->scheduleOf($member->employee_id, $date))->filter(fn (?Schedule $schedule) => $schedule?->shift !== null)->first();

        return [
            'shift' => $this->shiftPayload($schedule),
            'locations' => $group->locations()->where('is_active', true)->orderBy('name')->get(['attendance_locations.id', 'attendance_locations.name'])
                ->map(fn (AttendanceLocation $location) => ['id' => $location->id, 'name' => $location->name])->values()->all(),
            'members' => $members->map(function (WorkGroupMember $member) use ($date, $locked) {
                $day = $this->dayOf($member->employee_id, $date);
                $status = $this->currentStatus($member->employee_id, $date, $day);
                $skip = match (true) {
                    $locked => 'period_locked',
                    ! app(SubUnitAccess::class)->canAccessEmployeeOn($member->employee_id, $date) => 'outside_sub_unit',
                    in_array($status, ['on_leave', 'permit', 'sick'], true) => 'on_leave',
                    $status === 'complete' => 'already_complete',
                    default => null,
                };

                return [
                    'employee' => EmployeeIdentity::of($member->employee, $date),
                    'current_status' => $status,
                    'existing' => $day === null ? null : ['clock_in' => $day->clock_in_at?->format('H:i'), 'clock_out' => $day->clock_out_at?->format('H:i')],
                    'selectable' => $skip === null,
                    'skip_reason' => $skip,
                ];
            })->all(),
        ];
    }

    /**
     * Simpan absen manual untuk satu atau banyak karyawan pada satu tanggal.
     *
     * @param  array{mode: string, date: string, work_group_id: ?string, location_mode: string, location_id: ?string, field_duty_place: ?string, reason: string, note: ?string}  $common
     * @param  list<array{employee_id: string, clock_type: string, clock_in: ?string, clock_out: ?string}>  $entries
     * @return array{created: list<array{id: string, employee_id: string, date: string}>, skipped: list<array{employee_id: string, reason: string}>, failed: list<array{employee_id: string, message: string}>}
     */
    public function store(array $common, array $entries, ?UploadedFile $attachment, User $user): array
    {
        $date = $common['date'];
        $result = ['created' => [], 'skipped' => [], 'failed' => []];
        $attachmentFile = null;

        foreach ($entries as $entry) {
            $employeeId = $entry['employee_id'];
            $day = $this->dayOf($employeeId, $date);
            $blocked = $this->blockedReason($employeeId, $date, $day);
            if ($blocked !== null) {
                $result['skipped'][] = ['employee_id' => $employeeId, 'reason' => $blocked];

                continue;
            }

            $schedule = $this->scheduleOf($employeeId, $date);
            $clockIn = $day?->clock_in_at ?? $this->timeOn($date, $entry['clock_in']);
            $clockOut = $day?->clock_out_at ?? $this->timeOn($date, $entry['clock_out']);
            if ($clockIn !== null && $clockOut !== null && $clockOut->lessThanOrEqualTo($clockIn)) {
                $clockOut->addDay();
            }
            if ($clockIn === null && $clockOut === null) {
                $result['failed'][] = ['employee_id' => $employeeId, 'message' => 'Jam masuk atau jam pulang wajib diisi'];

                continue;
            }

            $manual = DB::transaction(function () use ($common, $entry, $date, $schedule, $clockIn, $clockOut, $attachment, &$attachmentFile, $user, $employeeId) {
                if ($attachment !== null && $attachmentFile === null) {
                    $attachmentFile = $this->files->store($attachment, 'absen-manual');
                }
                $manual = ManualAttendance::query()->create([
                    'employee_id' => $employeeId,
                    'date' => $date,
                    'mode' => $common['mode'],
                    'work_group_id' => $common['work_group_id'],
                    'clock_type' => $entry['clock_type'],
                    'clock_in' => $entry['clock_in'],
                    'clock_out' => $entry['clock_out'],
                    'location_mode' => $common['location_mode'],
                    'attendance_location_id' => $common['location_mode'] === 'work_location' ? $common['location_id'] : null,
                    'field_duty_place' => $common['location_mode'] === 'field_duty' ? $common['field_duty_place'] : null,
                    // Absen oleh admin dari aplikasi: posisi GPS HP admin.
                    'latitude' => $common['latitude'] ?? null,
                    'longitude' => $common['longitude'] ?? null,
                    'accuracy_m' => $common['accuracy_m'] ?? null,
                    'reason' => $common['reason'],
                    'note' => $common['note'],
                    'attachment_file_id' => $attachmentFile?->id,
                    'created_by' => $user->id,
                ]);

                $this->days->write($employeeId, $date, [
                    'status_code' => AttendanceCode::Work->value,
                    'clock_in_at' => $clockIn,
                    'clock_out_at' => $clockOut,
                    'worked_minutes' => $clockIn !== null && $clockOut !== null ? (int) $clockIn->diffInMinutes($clockOut) : null,
                    'late_minutes' => $schedule?->shift !== null && $clockIn !== null ? ShiftWindow::lateMinutes($schedule, $clockIn) : null,
                    'early_leave_minutes' => $schedule?->shift !== null && $clockOut !== null ? ShiftWindow::earlyLeaveMinutes($schedule, $clockOut) : null,
                    'schedule_id' => $schedule?->id,
                    'notes' => 'Absen manual: '.$common['reason'],
                ], AttendanceSource::Manual);

                AuditLogger::record(AuditAction::Created, AuditEntity::ManualAttendance, $manual->id, $this->label($manual), [
                    AuditLogger::change('tanggal', null, $date),
                    AuditLogger::change('jam masuk', null, $clockIn?->format('H:i')),
                    AuditLogger::change('jam pulang', null, $clockOut?->format('H:i')),
                    AuditLogger::change('alasan', null, $common['reason']),
                ]);

                return $manual;
            });

            $result['created'][] = ['id' => $manual->id, 'employee_id' => $employeeId, 'date' => $date];
        }

        return $result;
    }

    /** Batalkan absen manual; attendance_days hari itu dihitung ulang dari absen aplikasi. */
    public function cancel(ManualAttendance $manual, string $reason, User $user): ManualAttendance
    {
        $date = $manual->date->toDateString();

        DB::transaction(function () use ($manual, $reason, $user, $date) {
            $manual->update(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);

            $stillManual = ManualAttendance::query()->active()->where('employee_id', $manual->employee_id)->whereDate('date', $date)->exists();
            if (! $stillManual) {
                $this->days->clear($manual->employee_id, $date, AttendanceSource::Manual);
                $this->recap->recompute($manual->employee_id, $date);
            }

            AuditLogger::record(AuditAction::Cancelled, AuditEntity::ManualAttendance, $manual->id, $this->label($manual), [
                AuditLogger::change('alasan batal', null, $reason),
            ]);
        });

        return $manual->refresh();
    }

    /**
     * Detail satu absen manual.
     *
     * @return array<string, mixed>
     */
    public function detail(ManualAttendance $manual): array
    {
        $manual->loadMissing(['employee', 'location', 'attachment', 'creator.employee', 'canceller.employee']);
        $date = $manual->date->toDateString();

        return [
            'id' => $manual->id,
            'employee' => EmployeeIdentity::of($manual->employee, $date),
            'date' => $date,
            'shift' => $this->shiftPayload($this->scheduleOf($manual->employee_id, $date)),
            'clock_in' => $manual->clock_in === null ? null : substr((string) $manual->clock_in, 0, 5),
            'clock_out' => $manual->clock_out === null ? null : substr((string) $manual->clock_out, 0, 5),
            'clock_type' => $manual->clock_type,
            'mode' => $manual->mode,
            'location_mode' => $manual->location_mode,
            'location_name' => $manual->location_mode === 'field_duty' ? $manual->field_duty_place : $manual->location?->name,
            'reason' => $manual->reason,
            'note' => $manual->note,
            'attachment' => $manual->attachment === null ? null : [
                'name' => $manual->attachment->original_name,
                'size' => $manual->attachment->size_bytes,
                'url' => config('hr.file_url_prefix')."/manual-attendances/{$manual->id}/attachment",
            ],
            'created_by' => $this->userRef($manual->creator),
            'created_at' => $manual->created_at?->toIso8601String(),
            'cancelled_at' => $manual->cancelled_at?->toIso8601String(),
            'cancelled_by' => $this->userRef($manual->canceller),
            'cancel_reason' => $manual->cancel_reason,
        ];
    }

    /** Alasan hari itu tidak bisa diisi absen manual (null = bisa). */
    public function blockedReason(string $employeeId, string $date, ?AttendanceDay $day): ?string
    {
        if (PayrollPeriod::isLockedOn($date)) {
            return 'period_locked';
        }
        $status = $this->currentStatus($employeeId, $date, $day);

        return match ($status) {
            'on_leave', 'permit', 'sick' => 'on_leave',
            'complete' => 'already_complete',
            default => null,
        };
    }

    /** not_clocked | complete | clock_in_only | clock_out_only | on_leave | permit | sick */
    private function currentStatus(string $employeeId, string $date, ?AttendanceDay $day): string
    {
        $byCode = match ($day?->status_code) {
            AttendanceCode::Leave => 'on_leave',
            AttendanceCode::Permission => 'permit',
            AttendanceCode::Sick => 'sick',
            default => null,
        };
        if ($byCode !== null) {
            return $byCode;
        }

        $approvedLeave = SelfServiceRequest::query()
            ->where('employee_id', $employeeId)
            ->whereIn('type', [SelfServiceType::Leave->value, SelfServiceType::Permit->value])
            ->where('status', SelfServiceStatus::Approved->value)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->where(fn ($query) => $query->whereNull('all_day')->orWhere('all_day', true))
            ->value('type');
        if ($approvedLeave !== null) {
            return $approvedLeave === SelfServiceType::Leave->value ? 'on_leave' : 'permit';
        }

        return match (true) {
            $day?->clock_in_at !== null && $day->clock_out_at !== null => 'complete',
            $day?->clock_in_at !== null => 'clock_in_only',
            $day?->clock_out_at !== null => 'clock_out_only',
            default => 'not_clocked',
        };
    }

    private function dayOf(string $employeeId, string $date): ?AttendanceDay
    {
        return AttendanceDay::query()->where('employee_id', $employeeId)->whereDate('date', $date)->first();
    }

    private function scheduleOf(string $employeeId, string $date): ?Schedule
    {
        return Schedule::query()->with('shift')->where('employee_id', $employeeId)->whereDate('work_date', $date)->whereNotNull('shift_id')->first();
    }

    /** @return array{code: string, name: string, start: string, end: string}|null */
    private function shiftPayload(?Schedule $schedule): ?array
    {
        if ($schedule?->shift === null) {
            return null;
        }

        return [
            'code' => $schedule->shift->code,
            'name' => $schedule->shift->name,
            'start' => $schedule->planned_start?->format('H:i') ?? $schedule->shift->startTime(),
            'end' => $schedule->planned_end?->format('H:i') ?? $schedule->shift->endTime(),
        ];
    }

    private function timeOn(string $date, ?string $time): ?Carbon
    {
        // Jam dinding unit, disimpan tanpa zona (sama dengan absen aplikasi, lihat LocalTime).
        return blank($time) ? null : Carbon::parse("{$date} {$time}");
    }

    private function label(ManualAttendance $manual): string
    {
        $employee = $manual->employee ?? Employee::query()->find($manual->employee_id);

        return ($employee?->name ?? 'Karyawan').' — '.$manual->date->toDateString();
    }

    /** @return array{id: string, name: string}|null */
    private function userRef(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->employee?->name ?? $user->name];
    }
}
