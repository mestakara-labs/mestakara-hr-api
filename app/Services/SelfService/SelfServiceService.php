<?php

namespace App\Services\SelfService;

use App\Enums\AttendanceEventType;
use App\Enums\AttendanceReviewStatus;
use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use App\Enums\PayrollPeriodStatus;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\MobileNotification;
use App\Models\OvertimeSetting;
use App\Models\PayrollPeriod;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceDayService;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\OvertimeEntryService;
use App\Services\Attendance\OvertimeRules;
use App\Services\Audit\AuditLogger;
use App\Services\FileStorage;
use App\Services\Mobile\DailyRecap;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\SupervisorTree;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PENGAJUAN LAYANAN MANDIRI (Bagian F3/F4, PRD 4.12–4.15, 7.6):
 *
 *   karyawan mengajukan (izin / cuti / lembur; dinas luar dari absen)    → pending_supervisor, notifikasi ke atasan
 *   atasan (seluruh leluhur pada TANGGAL pengajuan) setuju               → pending_hr      | tolak (wajib alasan) → rejected
 *   Admin SDM verifikasi                                                 → approved        | tolak → rejected
 *       izin/cuti  → attendance_days diisi kode jenisnya (sumber manual)
 *       lembur     → overtime_entries baru (sumber mobile)
 *       dinas luar → absen dinas luar ditandai valid & masuk rekap harian
 *   karyawan membatalkan selama masih menunggu atasan (Aturan Pengajuan)  → cancelled
 *
 * Verifikasi ditolak 422 bila periode upah tanggal itu sudah dikunci. Keputusan Admin SDM dicatat di log audit.
 */
class SelfServiceService
{
    public function __construct(
        private SupervisorTree $tree,
        private EmployeeContext $context,
        private FileStorage $files,
        private AttendanceDayService $days,
        private DailyRecap $recap,
    ) {}

    // ---------------------------------------------------------------------
    // Karyawan
    // ---------------------------------------------------------------------

    /**
     * Ajukan izin / cuti.
     *
     * @param  array<string, mixed>  $input  hasil validasi LeaveRequestRequest
     */
    public function submitLeave(User $user, array $input, ?UploadedFile $attachment): SelfServiceRequest
    {
        $settings = SelfServiceSetting::current();
        $employee = $user->employee;
        // leave_type_id diutamakan; nama jenis hanya cadangan untuk aplikasi lama yang belum mengirim id.
        $type = filled($input['leave_type_id'] ?? null)
            ? LeaveType::query()->where('is_active', true)->find($input['leave_type_id'])
            : LeaveType::query()->where('is_active', true)->where('name', $input['type'] ?? '')->first();
        if ($type === null) {
            throw new MobileException(422, 'Jenis izin/cuti tidak aktif.', 'validation_failed');
        }

        $start = Carbon::parse($input['start_date']);
        $end = Carbon::parse($input['end_date'] ?? $input['start_date']);
        $today = LocalTime::today();
        if ($end->lessThan($start)) {
            throw new MobileException(422, 'Tanggal selesai harus sama atau setelah tanggal mulai.', 'validation_failed');
        }
        if ($type->group === 'leave' && $start->lessThan($today->copy()->addDays($settings->leave_min_notice_days))) {
            throw new MobileException(422, "Cuti diajukan paling lambat H-{$settings->leave_min_notice_days}.", 'too_late');
        }
        if ($type->group === 'permit' && $start->lessThan($today->copy()->subDays(7))) {
            throw new MobileException(422, 'Izin hanya bisa diajukan untuk 7 hari terakhir atau setelahnya.', 'too_late');
        }

        $hours = 0.0;
        if ($type->isHourly()) {
            if (! $start->equalTo($end) || empty($input['start_time']) || empty($input['end_time'])) {
                throw new MobileException(422, 'Izin per jam wajib satu tanggal dengan jam mulai dan jam selesai.', 'validation_failed');
            }
            $minutes = OvertimeRules::minutes($input['start_time'], $input['end_time']);
            if ($minutes <= 0 || $input['end_time'] <= $input['start_time']) {
                throw new MobileException(422, 'Jam selesai harus setelah jam mulai.', 'validation_failed');
            }
            $hours = round($minutes / 60, 2);
        }
        $days = $type->isHourly() ? 0.0 : (float) $this->durationDays($employee, $type, $start, $end);
        if (! $type->isHourly() && $days <= 0) {
            throw new MobileException(422, 'Tidak ada hari kerja pada rentang tanggal itu.', 'validation_failed');
        }
        if ($attachment === null && $type->requiresAttachment($days)) {
            throw new MobileException(422, "{$type->name} wajib melampirkan dokumen pendukung.", 'attachment_required');
        }
        $this->ensureNoOverlap($employee, $start, $end);

        $substituteId = $input['substitute_id'] ?? null;
        if ($substituteId !== null && ! in_array($substituteId, $this->coworkerIds($employee), true)) {
            throw new MobileException(422, 'Pengganti harus rekan satu regu.', 'validation_failed');
        }

        return DB::transaction(function () use ($user, $employee, $type, $start, $end, $input, $days, $hours, $substituteId, $attachment) {
            $request = $this->create($user, $employee, [
                'type' => $type->group === 'leave' ? SelfServiceType::Leave : SelfServiceType::Permit,
                'leave_type_id' => $type->id,
                'start_date' => $start,
                'end_date' => $end,
                'all_day' => ! $type->isHourly(),
                'start_time' => $type->isHourly() ? $input['start_time'] : null,
                'end_time' => $type->isHourly() ? $input['end_time'] : null,
                'duration_days' => $days,
                'duration_hours' => $hours,
                'reason' => $input['reason'],
                'substitute_employee_id' => $substituteId,
                'phone' => $input['phone'] ?? null,
            ]);
            if ($attachment !== null && $type->attachment_rule !== 'none') {
                $request->files()->attach($this->files->store($attachment, 'lampiran-pengajuan')->id);
            }

            return $request;
        });
    }

    /**
     * Catat lembur (OT-03). Batas: paling lambat H+n (Aturan Pengajuan), kelipatan & batas jam per hari (Pengaturan Lembur).
     *
     * @param  array{date: string, start_time: string, end_time: string, description: string}  $input
     */
    public function submitOvertime(User $user, array $input): SelfServiceRequest
    {
        $settings = SelfServiceSetting::current();
        $overtime = OvertimeSetting::current();
        $employee = $user->employee;
        $date = Carbon::parse($input['date']);
        $today = LocalTime::today();

        if ($date->greaterThan($today)) {
            throw new MobileException(422, 'Lembur dicatat setelah dikerjakan.', 'validation_failed');
        }
        if ($date->lessThan($today->copy()->subDays($settings->overtime_record_max_days_after))) {
            throw new MobileException(422, "Lembur dicatat paling lambat H+{$settings->overtime_record_max_days_after}.", 'too_late');
        }
        $minutes = OvertimeRules::minutes($input['start_time'], $input['end_time']);
        if ($input['start_time'] === $input['end_time'] || $minutes <= 0) {
            throw new MobileException(422, 'Jam selesai harus setelah jam mulai.', 'validation_failed');
        }
        if ($minutes % max($overtime->time_step_minutes, 1) !== 0) {
            throw new MobileException(422, "Lembur dicatat dalam kelipatan {$overtime->time_step_minutes} menit.", 'validation_failed');
        }
        if ($minutes > $overtime->max_hours_per_day * 60) {
            throw new MobileException(422, "Lembur maksimal {$overtime->max_hours_per_day} jam per hari.", 'validation_failed');
        }
        $this->ensureOutsideShift($employee, $date->toDateString(), $input['start_time'], $input['end_time']);
        $minStart = $this->earliestOvertimeStart($employee, $date->toDateString(), $settings);
        if ($minStart !== null && $input['start_time'] < $minStart) {
            throw new MobileException(422, "Lembur hari itu paling cepat dimulai pukul {$minStart}.", 'validation_failed');
        }
        $this->ensureNoOvertimeOverlap($employee, $input);

        return DB::transaction(fn () => $this->create($user, $employee, [
            'type' => SelfServiceType::Overtime,
            'start_date' => $date,
            'end_date' => $date,
            'all_day' => false,
            'start_time' => $input['start_time'],
            'end_time' => $input['end_time'],
            'duration_hours' => round($minutes / 60, 2),
            'reason' => trim($input['description']),
            'details' => ['overtime_type' => OvertimeType::Regular->value],
        ]));
    }

    /** Absen masuk dinas luar → pengajuan dinas luar; absen pulang dinas luar dilekatkan ke pengajuan hari itu. */
    public function fieldDutyFromEvent(AttendanceEvent $event, Employee $employee): void
    {
        $existing = SelfServiceRequest::query()
            ->where('employee_id', $employee->id)
            ->where('type', SelfServiceType::FieldDuty)
            ->whereDate('start_date', $event->work_date->toDateString())
            ->first();

        if ($existing !== null) {
            $column = $event->event_type === AttendanceEventType::ClockIn ? 'attendance_event_id' : 'clock_out_event_id';
            $existing->update([$column => $event->id]);
            if ($existing->status === SelfServiceStatus::Approved) {
                $this->approveFieldDutyEvents($existing->refresh());
            }

            return;
        }

        $user = User::query()->where('employee_id', $employee->id)->first();
        $details = $event->field_duty ?? [];
        $this->create($user, $employee, [
            'type' => SelfServiceType::FieldDuty,
            'start_date' => $event->work_date,
            'end_date' => $event->work_date,
            'all_day' => true,
            'duration_days' => 1,
            'reason' => $details['agenda'] ?? null,
            'details' => $details,
            $event->event_type === AttendanceEventType::ClockIn ? 'attendance_event_id' : 'clock_out_event_id' => $event->id,
        ]);
    }

    /** Batalkan pengajuan sendiri (hanya selama menunggu atasan, sesuai Aturan Pengajuan). */
    public function cancel(User $user, SelfServiceRequest $request): SelfServiceRequest
    {
        $rule = SelfServiceSetting::current()->employee_cancel_rule;
        if ($request->employee_id !== $user->employee_id) {
            throw new MobileException(404, 'Pengajuan tidak ditemukan.', 'not_found');
        }
        if ($rule === SelfServiceSetting::CANCEL_NEVER || $request->status !== SelfServiceStatus::PendingSupervisor || $request->type === SelfServiceType::FieldDuty) {
            throw new MobileException(422, 'Pengajuan sudah diproses. Perubahan hanya lewat Admin SDM.', 'not_cancellable');
        }

        $request->update(['status' => SelfServiceStatus::Cancelled, 'cancelled_at' => now()]);

        return $request;
    }

    // ---------------------------------------------------------------------
    // Atasan
    // ---------------------------------------------------------------------

    /** Atasan (leluhur mana pun pada tanggal pengajuan) boleh memutuskan pengajuan ini? */
    public function isApprover(User $user, SelfServiceRequest $request): bool
    {
        return $user->employee_id !== null
            && $user->employee_id !== $request->employee_id
            && $this->tree->isSupervisorOf($user->employee_id, $request->employee_id, $request->start_date);
    }

    public function decideAsSupervisor(User $user, SelfServiceRequest $request, string $decision, ?string $reason, ?string $note): SelfServiceRequest
    {
        if (! $this->isApprover($user, $request)) {
            throw new MobileException(404, 'Pengajuan tidak ditemukan.', 'not_found');
        }
        if ($request->status !== SelfServiceStatus::PendingSupervisor) {
            throw new MobileException(422, 'Pengajuan sudah diputuskan.', 'already_decided');
        }
        $reason = trim((string) $reason);
        if ($decision === 'reject' && $reason === '') {
            throw new MobileException(422, 'Alasan penolakan wajib diisi.', 'validation_failed');
        }

        return DB::transaction(function () use ($user, $request, $decision, $reason, $note) {
            $approved = $decision === 'approve';
            $request->update([
                'status' => $approved ? SelfServiceStatus::PendingHr : SelfServiceStatus::Rejected,
                'supervisor_decision' => $approved ? 'approved' : 'rejected',
                'supervisor_decided_by' => $user->id,
                'supervisor_decided_at' => now(),
                'supervisor_reason' => $approved ? null : $reason,
                'supervisor_note' => $note,
            ]);

            if (! $approved) {
                $this->closeFieldDuty($request, AttendanceReviewStatus::NeedsCorrection);
                MobileNotification::toEmployee($request->employee, 'request_rejected', 'Pengajuan ditolak atasan',
                    "{$request->summary()} ditolak: {$reason}", ['request_id' => $request->id]);
            }

            return $request;
        });
    }

    // ---------------------------------------------------------------------
    // Admin SDM (web)
    // ---------------------------------------------------------------------

    /** Verifikasi akhir: hanya pending_hr. 422 bila periode upah dikunci. */
    public function verify(SelfServiceRequest $request, ?string $note): SelfServiceRequest
    {
        if ($request->status !== SelfServiceStatus::PendingHr) {
            throw ValidationException::withMessages(['status' => 'Hanya pengajuan yang menunggu verifikasi Admin SDM yang bisa diverifikasi']);
        }
        $this->ensurePeriodsOpen($request);

        return DB::transaction(function () use ($request, $note) {
            $before = $request->status;
            match ($request->type) {
                SelfServiceType::Permit, SelfServiceType::Leave => $this->applyLeave($request),
                SelfServiceType::Overtime => $this->applyOvertime($request),
                SelfServiceType::FieldDuty => $this->approveFieldDutyEvents($request),
            };

            $request->update(['status' => SelfServiceStatus::Approved, 'hr_decided_by' => auth()->id(), 'hr_decided_at' => now(), 'hr_note' => $note]);
            $this->audit($request, $before, 'diverifikasi', $note);
            $this->notifyDecision($request, true, null);

            return $request;
        });
    }

    /**
     * Approval Lembur oleh Superadmin (desain v2 Bagian C): hanya pending_hr. Membuat baris lembur sumber mobile dengan jam
     * DISETUJUI ($start–$end), menyimpan jam & biaya disetujui di pengajuan, dan memberi tahu karyawan. Log audit
     * (entitas lembur) dicatat pemanggil.
     *
     * @param  array<string, mixed>  $approval  isian approved_* / biaya / penyesuaian yang disimpan di pengajuan
     */
    public function approveOvertime(SelfServiceRequest $request, string $start, string $end, array $approval, ?string $noteForEmployee): SelfServiceRequest
    {
        if ($request->type !== SelfServiceType::Overtime || $request->status !== SelfServiceStatus::PendingHr) {
            throw ValidationException::withMessages(['status' => 'Hanya lembur yang menunggu verifikasi yang bisa disetujui']);
        }
        $this->ensurePeriodsOpen($request);

        return DB::transaction(function () use ($request, $start, $end, $approval, $noteForEmployee) {
            $entry = app(OvertimeEntryService::class)->create(new AttendancePeriod($request->start_date->format('Y-m')), [
                'employee_id' => $request->employee_id,
                'overtime_type' => $request->details['overtime_type'] ?? OvertimeType::Regular->value,
                'date' => $request->start_date->toDateString(),
                'start_time' => $start,
                'end_time' => $end,
                'description' => (string) $request->reason,
            ]);
            $entry->update(['source' => OvertimeSource::Mobile]);

            $request->update([
                ...$approval,
                'overtime_entry_id' => $entry->id,
                'status' => SelfServiceStatus::Approved,
                'hr_decided_by' => auth()->id(),
                'hr_decided_at' => now(),
                'note_for_employee' => $noteForEmployee,
            ]);

            $date = $request->start_date->translatedFormat('j M Y');
            MobileNotification::toEmployee($request->employee, 'request_approved', 'Lembur disetujui',
                "Lembur {$date} disetujui {$start}–{$end}.".($noteForEmployee ? " Catatan: {$noteForEmployee}" : ''),
                ['request_id' => $request->id]);

            return $request;
        });
    }

    /** Tolak oleh Admin SDM (pending_supervisor maupun pending_hr). */
    public function reject(SelfServiceRequest $request, string $reasonCode, string $reason, ?string $noteForEmployee): SelfServiceRequest
    {
        if (! $request->status->isPending()) {
            throw ValidationException::withMessages(['status' => 'Pengajuan ini sudah selesai diproses']);
        }

        return DB::transaction(function () use ($request, $reasonCode, $reason, $noteForEmployee) {
            $before = $request->status;
            $request->update([
                'status' => SelfServiceStatus::Rejected,
                'hr_decided_by' => auth()->id(),
                'hr_decided_at' => now(),
                'reject_reason_code' => $reasonCode,
                'reject_reason' => $reason,
                'note_for_employee' => $noteForEmployee,
            ]);
            $this->closeFieldDuty($request, AttendanceReviewStatus::NeedsCorrection);
            $this->audit($request, $before, 'ditolak', $reason);
            $this->notifyDecision($request, false, $noteForEmployee ?: $reason);

            return $request;
        });
    }

    /** Pengingat untuk atasan yang belum memutuskan setelah n hari (perintah harian). Hasil: jumlah pengajuan. */
    public function remindSupervisors(): int
    {
        $days = SelfServiceSetting::current()->supervisor_reminder_days;
        $requests = SelfServiceRequest::query()
            ->with('employee')
            ->where('status', SelfServiceStatus::PendingSupervisor)
            ->whereNull('supervisor_reminded_at')
            ->where('submitted_at', '<=', now()->subDays($days))
            ->get();

        foreach ($requests as $request) {
            $this->notifySupervisors($request, 'approval_reminder', 'Pengajuan menunggu keputusan',
                "{$request->employee->name}: {$request->summary()} menunggu keputusan Anda sejak {$days} hari lalu.");
            $request->update(['supervisor_reminded_at' => now()]);
        }

        return $requests->count();
    }

    // ---------------------------------------------------------------------
    // Bantuan
    // ---------------------------------------------------------------------

    /** Lama izin/cuti dalam hari: hari kalender (day) atau hari kerja menurut jadwal (workday). */
    public function durationDays(Employee $employee, LeaveType $type, Carbon $start, Carbon $end): int
    {
        if ($type->unit === 'day') {
            return (int) $start->diffInDays($end) + 1;
        }

        $schedules = Schedule::query()
            ->where('employee_id', $employee->id)
            ->whereDateBetween('work_date', $start->toDateString(), $end->toDateString())
            ->get(['work_date', 'shift_id']);
        if ($schedules->isNotEmpty()) {
            return $schedules->whereNotNull('shift_id')->unique(fn (Schedule $schedule) => $schedule->work_date->toDateString())->count();
        }

        // Tanpa jadwal: Senin–Jumat.
        $count = 0;
        for ($day = $start->copy(); $day->lessThanOrEqualTo($end); $day->addDay()) {
            $count += $day->isWeekend() ? 0 : 1;
        }

        return $count;
    }

    /** @return list<string> id rekan satu regu hari ini (pilihan pengganti). */
    public function coworkerIds(Employee $employee): array
    {
        $groupIds = $this->context->workGroups($employee)->pluck('id');
        $today = LocalTime::today()->toDateString();

        return Employee::query()
            ->whereKeyNot($employee->id)
            ->whereHas('workGroupMemberships', fn ($members) => $members
                ->whereIn('work_group_id', $groupIds)
                ->whereDate('start_date', '<=', $today)
                ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $today)))
            ->pluck('id')
            ->all();
    }

    /** @param  array<string, mixed>  $attributes */
    private function create(?User $user, Employee $employee, array $attributes): SelfServiceRequest
    {
        $request = SelfServiceRequest::query()->create([
            'number' => $this->nextNumber(),
            'employee_id' => $employee->id,
            'user_id' => $user?->id,
            'status' => SelfServiceStatus::PendingSupervisor,
            'submitted_at' => now(),
            ...$attributes,
        ]);

        $this->notifySupervisors($request, 'approval_new', 'Pengajuan baru dari bawahan', "{$employee->name}: {$request->summary()}.");

        return $request;
    }

    /** Nomor pengajuan per bulan, mis. PGJ-2611-0007. */
    private function nextNumber(): string
    {
        $prefix = 'PGJ-'.LocalTime::today()->format('ym').'-';
        $last = SelfServiceRequest::query()->where('number', 'like', $prefix.'%')->lockForUpdate()->max('number');
        $next = $last === null ? 1 : ((int) substr($last, strlen($prefix))) + 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function ensureNoOverlap(Employee $employee, Carbon $start, Carbon $end): void
    {
        $overlap = SelfServiceRequest::query()
            ->where('employee_id', $employee->id)
            ->whereIn('type', [SelfServiceType::Permit->value, SelfServiceType::Leave->value])
            ->whereIn('status', [SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value, SelfServiceStatus::Approved->value])
            ->where('all_day', true)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->exists();
        if ($overlap) {
            throw new MobileException(422, 'Sudah ada pengajuan izin/cuti pada tanggal itu.', 'overlap');
        }
    }

    /** @param  array{date: string, start_time: string, end_time: string}  $input */
    private function ensureNoOvertimeOverlap(Employee $employee, array $input): void
    {
        $pending = SelfServiceRequest::query()
            ->where('employee_id', $employee->id)
            ->where('type', SelfServiceType::Overtime)
            ->whereIn('status', [SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value])
            ->whereDate('start_date', $input['date'])
            ->get();
        foreach ($pending as $other) {
            if (OvertimeRules::overlaps($input, ['date' => $input['date'], 'start_time' => substr((string) $other->start_time, 0, 5), 'end_time' => substr((string) $other->end_time, 0, 5)])) {
                throw new MobileException(422, 'Tumpang tindih dengan pengajuan lembur lain.', 'overlap');
            }
        }
    }

    /** Lembur tidak boleh tumpang tindih dengan shift terjadwal hari itu (lembur = di luar jam kerja). */
    private function ensureOutsideShift(Employee $employee, string $date, string $startTime, string $endTime): void
    {
        $schedule = Schedule::query()->with('shift')->where('employee_id', $employee->id)->whereDate('work_date', $date)
            ->whereNotNull('shift_id')->whereNotNull('planned_start')->first();
        if ($schedule === null) {
            return;
        }

        $start = Carbon::parse("{$date} {$startTime}");
        $end = Carbon::parse("{$date} {$endTime}");
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }
        if ($start->lessThan($schedule->planned_end) && $end->greaterThan($schedule->planned_start)) {
            $shift = $schedule->planned_start->format('H:i').'–'.$schedule->planned_end->format('H:i');
            throw new MobileException(422, "Lembur tumpang tindih dengan shift hari itu ({$shift}). Lembur dimulai setelah shift selesai.", 'overlap_shift');
        }
    }

    /** Jam mulai lembur paling cepat: selesai shift hari itu + menit di Aturan Pengajuan (null = tanpa batas). */
    private function earliestOvertimeStart(Employee $employee, string $date, SelfServiceSetting $settings): ?string
    {
        if ($settings->overtime_min_start_after_shift_minutes === null) {
            return null;
        }
        $schedule = Schedule::query()->where('employee_id', $employee->id)->whereDate('work_date', $date)->whereNotNull('planned_end')->first();
        if ($schedule === null || $schedule->planned_end->toDateString() !== $date) {
            return null;
        }

        return $schedule->planned_end->copy()->addMinutes($settings->overtime_min_start_after_shift_minutes)->format('H:i');
    }

    private function ensurePeriodsOpen(SelfServiceRequest $request): void
    {
        $periods = [];
        for ($day = $request->start_date->copy()->startOfMonth(); $day->lessThanOrEqualTo($request->end_date); $day->addMonth()) {
            $periods[] = $day->format('Y-m');
        }
        $locked = PayrollPeriod::query()->whereIn('period', $periods)->where('status', PayrollPeriodStatus::Locked)->pluck('period');
        if ($locked->isNotEmpty()) {
            throw ValidationException::withMessages(['period' => 'Periode upah '.$locked->implode(', ').' sudah dikunci']);
        }
    }

    /** Izin / cuti: isi attendance_days dengan kode jenisnya (izin per jam berkode K tidak mengubah absensi). */
    private function applyLeave(SelfServiceRequest $request): void
    {
        $type = $request->leaveType;
        if ($type === null || $type->isHourly()) {
            return;
        }

        $dates = [];
        for ($day = $request->start_date->copy(); $day->lessThanOrEqualTo($request->end_date); $day->addDay()) {
            $dates[] = $day->toDateString();
        }
        if ($type->unit === 'workday') {
            $scheduled = Schedule::query()
                ->where('employee_id', $request->employee_id)
                ->whereDateBetween('work_date', $request->start_date->toDateString(), $request->end_date->toDateString())
                ->get(['work_date', 'shift_id']);
            $dates = $scheduled->isNotEmpty()
                ? $scheduled->whereNotNull('shift_id')->map(fn (Schedule $schedule) => $schedule->work_date->toDateString())->unique()->values()->all()
                : array_values(array_filter($dates, fn (string $date) => ! Carbon::parse($date)->isWeekend()));
        }

        $this->days->writeMany(array_map(fn (string $date) => [
            'employee_id' => $request->employee_id,
            'date' => $date,
            'values' => ['status_code' => $type->attendance_code, 'notes' => "{$type->name} ({$request->number})"],
        ], $dates), AttendanceSource::Manual);
    }

    /** Lembur: buat baris lembur sumber mobile (aturan lembur yang sudah ada tetap berlaku, 422 bila dilanggar). */
    private function applyOvertime(SelfServiceRequest $request): void
    {
        $entry = app(OvertimeEntryService::class)->create(new AttendancePeriod($request->start_date->format('Y-m')), [
            'employee_id' => $request->employee_id,
            'overtime_type' => $request->details['overtime_type'] ?? OvertimeType::Regular->value,
            'date' => $request->start_date->toDateString(),
            'start_time' => substr((string) $request->start_time, 0, 5),
            'end_time' => substr((string) $request->end_time, 0, 5),
            'description' => (string) $request->reason,
        ]);
        $entry->update(['source' => OvertimeSource::Mobile]);
        $request->overtime_entry_id = $entry->id;
    }

    /** Dinas luar disetujui: absen masuk/pulangnya ditandai valid dan masuk rekap harian. */
    private function approveFieldDutyEvents(SelfServiceRequest $request): void
    {
        $this->closeFieldDuty($request, AttendanceReviewStatus::Reviewed);
        $this->recap->recompute($request->employee_id, $request->start_date->toDateString());
    }

    private function closeFieldDuty(SelfServiceRequest $request, AttendanceReviewStatus $status): void
    {
        if ($request->type !== SelfServiceType::FieldDuty) {
            return;
        }

        AttendanceEventReview::query()
            ->whereIn('attendance_event_id', array_filter([$request->attendance_event_id, $request->clock_out_event_id]))
            ->where('status', AttendanceReviewStatus::AwaitingSupervisor)
            ->update(['status' => $status, 'reviewed_by' => auth()->id(), 'reviewed_at' => now(), 'updated_at' => now()]);
    }

    private function notifySupervisors(SelfServiceRequest $request, string $type, string $title, string $body): void
    {
        $ids = $this->tree->directSupervisorIdsOf($request->employee_id, $request->start_date);
        foreach (Employee::query()->whereKey($ids)->get() as $supervisor) {
            MobileNotification::toEmployee($supervisor, $type, $title, $body, ['request_id' => $request->id]);
        }
    }

    private function notifyDecision(SelfServiceRequest $request, bool $approved, ?string $note): void
    {
        $summary = $request->summary();
        MobileNotification::toEmployee($request->employee, $approved ? 'request_approved' : 'request_rejected',
            $approved ? 'Pengajuan disetujui' : 'Pengajuan ditolak',
            $approved ? "{$summary} sudah diverifikasi Admin SDM." : "{$summary} ditolak Admin SDM".($note ? ": {$note}" : '.'),
            ['request_id' => $request->id]);

        if ($request->supervisor_decided_by !== null) {
            $supervisor = User::query()->find($request->supervisor_decided_by);
            MobileNotification::toEmployee($supervisor?->employee, 'request_verified', 'Hasil verifikasi pengajuan',
                "{$request->employee->name}: {$summary} ".($approved ? 'disetujui' : 'ditolak').' Admin SDM.', ['request_id' => $request->id]);
        }
    }

    private function audit(SelfServiceRequest $request, SelfServiceStatus $before, string $decision, ?string $note): void
    {
        AuditLogger::record(AuditAction::Updated, AuditEntity::SelfServiceRequest, $request->id, "{$request->number} {$request->employee->name}", array_values(array_filter([
            AuditLogger::change('status', $before->value, $request->status->value),
            AuditLogger::change('keputusan', null, $decision),
            $note ? AuditLogger::change('catatan', null, $note) : null,
        ])));
    }
}
