<?php

namespace App\Services\SelfService;

use App\Enums\EmployeeActiveStatus;
use App\Enums\OvertimeType;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\OvertimeEntry;
use App\Models\OvertimeSetting;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Models\User;
use App\Services\Attendance\OvertimeRules;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\MobileCapabilities;
use App\Services\Mobile\SupervisorTree;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PENGAJUAN LEMBUR KOLEKTIF DARI APLIKASI (desain mobile, keputusan pemilik 28 Nov 2026):
 *
 *   - Hanya Mandor / BRM-5 ke atas (MobileCapabilities::canSubmitOvertime) yang bisa mengajukan, untuk dirinya sendiri
 *     dan/atau bawahannya (seluruh keturunan). Atasan tidak bisa dipilih.
 *   - Satu dokumen = satu karyawan; dokumen yang dikirim bersamaan berbagi batch_id, jam & uraian sama.
 *   - Disetujui atasan LANGSUNG pengaju (lewat /mobile/approvals) → Superadmin (akhir, boleh menyesuaikan jam/uraian).
 *     Pengaju tanpa atasan langsung → langsung menunggu Superadmin.
 *   - Satu karyawan tidak bisa diajukan dua kali pada jam yang tumpang tindih dengan pengajuan yang MASIH MENUNGGU, atau
 *     dengan Lembur DW yang tercatat. Tumpang tindih dengan lembur reguler yang sudah tercatat / sudah disetujui BOLEH
 *     (data terakhir berlaku, 1 Des 2026): saat pengajuan baru disetujui, lembur lama diganti (referensi, lihat
 *     OvertimeEntryService). Semua karyawan diperiksa dulu; bila ada yang bermasalah tidak ada yang dibuat (422
 *     overtime_conflict, data.conflicts per karyawan) supaya aplikasi bisa melanjutkan tanpa karyawan itu.
 */
class OvertimeSubmission
{
    public function __construct(
        private SupervisorTree $tree,
        private EmployeeContext $context,
        private SelfServiceService $service,
    ) {}

    /**
     * Karyawan yang boleh dipilih pengaju pada tanggal itu: dirinya + bawahan aktif. Bila jam diisi, tiap karyawan diberi
     * `conflict` (null = bisa diajukan).
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(Employee $submitter, Carbon $date, ?string $start, ?string $end): array
    {
        $employees = $this->selectable($submitter, $date);
        $conflicts = $start === null || $end === null ? [] : $this->conflicts($employees, $date, $start, $end);
        $groups = $this->groupNames($employees->modelKeys(), $date);

        return $employees->map(function (Employee $employee) use ($submitter, $date, $conflicts, $groups) {
            $main = $this->context->mainAssignment($employee, $date);

            return [
                'employee_id' => $employee->id,
                'name' => $employee->name,
                'initials' => self::initials($employee->name),
                'position_title' => $main?->position?->title,
                'brm_level' => $main?->position?->brm_level,
                'work_group_name' => $groups[$employee->id] ?? null,
                'employment_status' => $employee->employment_status,
                'is_self' => $employee->id === $submitter->id,
                'conflict' => $conflicts[$employee->id] ?? null,
            ];
        })->values()->all();
    }

    /**
     * Kirim pengajuan. Hasil: dokumen yang dibuat (urut: pengaju dulu, lalu nama).
     *
     * @param  array{employee_ids: list<string>, date: string, start_time: string, end_time: string, description: string}  $input
     * @return Collection<int, SelfServiceRequest>
     */
    public function submit(User $user, array $input): Collection
    {
        $submitter = $user->employee;
        $date = Carbon::parse($input['date']);
        $this->ensureCanSubmit($submitter, $date);
        $minutes = $this->checkedMinutes($date, $input['start_time'], $input['end_time']);

        $selectable = $this->selectable($submitter, $date)->keyBy('id');
        $ids = array_values(array_unique($input['employee_ids']));
        $outside = array_diff($ids, $selectable->keys()->all());
        if ($outside !== []) {
            throw new MobileException(422, 'Lembur hanya bisa diajukan untuk Anda sendiri dan bawahan Anda.', 'not_allowed', ['employee_ids' => array_values($outside)]);
        }
        $employees = new Collection(array_map(fn (string $id) => $selectable[$id], $ids));

        $conflicts = $this->conflicts($employees, $date, $input['start_time'], $input['end_time']);
        if ($conflicts !== []) {
            $first = reset($conflicts);
            throw new MobileException(422, $first['message'], 'overtime_conflict', ['conflicts' => array_values($conflicts)]);
        }

        $hasSupervisor = $this->tree->directSupervisorIdsOf($submitter->id, $date) !== [];

        $created = DB::transaction(function () use ($user, $submitter, $employees, $date, $input, $minutes, $hasSupervisor) {
            $batchId = (string) Str::uuid();

            return new Collection($employees
                ->sortBy(fn (Employee $employee) => ($employee->id === $submitter->id ? '0' : '1').$employee->name)
                ->map(fn (Employee $employee) => SelfServiceRequest::query()->create([
                    'number' => $this->service->nextNumber(),
                    'batch_id' => $batchId,
                    'type' => SelfServiceType::Overtime,
                    'employee_id' => $employee->id,
                    'user_id' => $user->id,
                    'submitted_by_employee_id' => $submitter->id,
                    'status' => $hasSupervisor ? SelfServiceStatus::PendingSupervisor : SelfServiceStatus::PendingHr,
                    'submitted_at' => now(),
                    'start_date' => $date,
                    'end_date' => $date,
                    'all_day' => false,
                    'start_time' => $input['start_time'],
                    'end_time' => $input['end_time'],
                    'duration_hours' => round($minutes / 60, 2),
                    'reason' => trim($input['description']),
                    'details' => ['overtime_type' => OvertimeType::Regular->value],
                ]))
                ->values()
                ->all());
        });

        $this->notify($submitter, $created, $hasSupervisor);

        return $created;
    }

    /** 403 bila bukan Mandor / BRM-5 ke atas pada tanggal lembur. */
    public function ensureCanSubmit(Employee $submitter, Carbon $date): void
    {
        if ($submitter->active_status !== EmployeeActiveStatus::Active->value || ! MobileCapabilities::canSubmitOvertime($submitter, $date)) {
            throw new MobileException(403, 'Pengajuan lembur khusus jabatan Mandor / BRM-5 ke atas.', 'not_allowed');
        }
    }

    /**
     * Dirinya + bawahan aktif (seluruh keturunan) pada tanggal itu. Urut: pengaju dulu, lalu nama.
     *
     * @return Collection<int, Employee>
     */
    public function selectable(Employee $submitter, Carbon $date): Collection
    {
        $ids = [$submitter->id, ...$this->tree->subordinateIdsOf($submitter->id, $date)];

        return Employee::query()
            ->with('assignments.position', 'assignments.subUnit')
            ->whereKey($ids)
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->get()
            ->sortBy(fn (Employee $employee) => ($employee->id === $submitter->id ? '0' : '1').$employee->name)
            ->values();
    }

    /**
     * Masalah per karyawan untuk jam itu (kosong = semua bisa diajukan). reason:
     *   already_submitted  pengajuan lain yang MASIH MENUNGGU tumpang tindih — beserta pengajunya
     *   already_recorded   Lembur DW yang sudah tercatat tumpang tindih (lembur reguler tercatat / pengajuan disetujui
     *                      tidak menghalangi: diganti saat pengajuan baru disetujui)
     *   overlap_shift      tumpang tindih dengan shift terjadwal karyawan itu
     *   too_early          sebelum batas mulai lembur setelah shift (Aturan Pengajuan)
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<string, array<string, mixed>> id karyawan → masalah pertama
     */
    public function conflicts(Collection $employees, Carbon $date, string $start, string $end): array
    {
        $day = $date->toDateString();
        $ids = $employees->modelKeys();
        $range = ['date' => $day, 'start_time' => $start, 'end_time' => $end];
        $settings = SelfServiceSetting::current();
        $requests = SelfServiceRequest::query()
            ->with(['submitter.assignments.position', 'employee'])
            ->whereIn('employee_id', $ids)
            ->where('type', SelfServiceType::Overtime)
            ->whereIn('status', [SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value])
            ->whereDate('start_date', $day)
            ->get()
            ->groupBy('employee_id');
        $linkedEntries = SelfServiceRequest::query()->whereNotNull('overtime_entry_id')->whereIn('employee_id', $ids)->pluck('overtime_entry_id')->all();
        // Pengajuan selalu Lembur Reguler: hanya lembur jenis lain (DW) yang menghalangi; reguler akan diganti saat disetujui.
        $entries = OvertimeEntry::query()->whereIn('employee_id', $ids)->whereDate('date', $day)->whereNotIn('id', $linkedEntries)
            ->where('overtime_type', '!=', OvertimeType::Regular)->get()->groupBy('employee_id');
        $schedules = Schedule::query()->whereIn('employee_id', $ids)->whereDate('work_date', $day)->whereNotNull('planned_start')->get()->keyBy('employee_id');

        $result = [];
        foreach ($employees as $employee) {
            $base = ['employee_id' => $employee->id, 'employee_name' => $employee->name];

            foreach ($requests->get($employee->id, []) as $other) {
                $otherRange = ['date' => $day, 'start_time' => self::time($other->approved_start_time ?? $other->start_time), 'end_time' => self::time($other->approved_end_time ?? $other->end_time)];
                if (! OvertimeRules::overlaps($range, $otherRange)) {
                    continue;
                }
                $by = $other->submitter ?? $other->employee;
                $byTitle = $by?->mainAssignment($date)?->position?->title;
                $result[$employee->id] = [...$base,
                    'reason' => 'already_submitted',
                    'message' => "Lembur {$employee->name} pada tanggal dan jam yang sama telah diajukan oleh {$by?->name}".($byTitle ? " ({$byTitle})" : '').'.',
                    'request_id' => $other->id,
                    'batch_id' => $other->batch_id ?? $other->id,
                    'date' => $day,
                    'start_time' => $otherRange['start_time'],
                    'end_time' => $otherRange['end_time'],
                    'submitted_by' => $by === null ? null : ['employee_id' => $by->id, 'name' => $by->name, 'position_title' => $byTitle],
                    'status' => $other->status->forEmployee(),
                    'stage' => $other->status->value,
                ];

                continue 2;
            }

            foreach ($entries->get($employee->id, []) as $entry) {
                $entryRange = ['date' => $day, 'start_time' => self::time($entry->start_time), 'end_time' => self::time($entry->end_time)];
                if (OvertimeRules::overlaps($range, $entryRange)) {
                    $result[$employee->id] = [...$base, 'reason' => 'already_recorded',
                        'message' => "Lembur {$employee->name} pada jam itu sudah tercatat ({$entryRange['start_time']}–{$entryRange['end_time']}).",
                        'date' => $day, 'start_time' => $entryRange['start_time'], 'end_time' => $entryRange['end_time'], 'status' => 'approved'];

                    continue 2;
                }
            }

            $schedule = $schedules->get($employee->id);
            if ($schedule !== null && $schedule->shift_id !== null && $schedule->planned_end !== null) {
                $from = Carbon::parse("{$day} {$start}");
                $to = Carbon::parse("{$day} {$end}");
                if ($to->lessThanOrEqualTo($from)) {
                    $to->addDay();
                }
                if ($from->lessThan($schedule->planned_end) && $to->greaterThan($schedule->planned_start)) {
                    $shift = $schedule->planned_start->format('H:i').'–'.$schedule->planned_end->format('H:i');
                    $result[$employee->id] = [...$base, 'reason' => 'overlap_shift',
                        'message' => "Lembur {$employee->name} tumpang tindih dengan shift hari itu ({$shift}). Lembur dimulai setelah shift selesai."];

                    continue;
                }
            }

            if ($settings->overtime_min_start_after_shift_minutes !== null && $schedule?->planned_end !== null && $schedule->planned_end->toDateString() === $day) {
                $minStart = $schedule->planned_end->copy()->addMinutes($settings->overtime_min_start_after_shift_minutes)->format('H:i');
                if ($start < $minStart) {
                    $result[$employee->id] = [...$base, 'reason' => 'too_early',
                        'message' => "Lembur {$employee->name} hari itu paling cepat dimulai pukul {$minStart}."];
                }
            }
        }

        return $result;
    }

    /** Aturan umum jam: tidak di masa depan, paling lambat H+N, jam selesai setelah mulai, kelipatan, maks. per hari. */
    private function checkedMinutes(Carbon $date, string $start, string $end): int
    {
        $settings = SelfServiceSetting::current();
        $overtime = OvertimeSetting::current();
        $today = LocalTime::today();

        if ($date->greaterThan($today)) {
            throw new MobileException(422, 'Lembur dicatat setelah dikerjakan.', 'validation_failed');
        }
        if ($date->lessThan($today->copy()->subDays($settings->overtime_record_max_days_after))) {
            throw new MobileException(422, "Lembur dicatat paling lambat H+{$settings->overtime_record_max_days_after}.", 'too_late');
        }
        $minutes = OvertimeRules::minutes($start, $end);
        if ($start === $end || $minutes <= 0) {
            throw new MobileException(422, 'Jam selesai harus setelah jam mulai.', 'validation_failed');
        }
        if ($minutes % max($overtime->time_step_minutes, 1) !== 0) {
            throw new MobileException(422, "Lembur dicatat dalam kelipatan {$overtime->time_step_minutes} menit.", 'validation_failed');
        }
        if ($minutes > $overtime->max_hours_per_day * 60) {
            throw new MobileException(422, "Lembur maksimal {$overtime->max_hours_per_day} jam per hari.", 'validation_failed');
        }

        return $minutes;
    }

    /** Satu notifikasi per kiriman ke atasan langsung pengaju, dan satu ke tiap karyawan (selain pengaju) yang diajukan. */
    private function notify(Employee $submitter, Collection $created, bool $hasSupervisor): void
    {
        $first = $created->first();
        $date = $first->start_date->translatedFormat('j M Y');
        $count = $created->count();
        if ($hasSupervisor) {
            $supervisors = Employee::query()->whereKey($this->tree->directSupervisorIdsOf($submitter->id, $first->start_date))->get();
            foreach ($supervisors as $supervisor) {
                MobileNotification::toEmployee($supervisor, 'approval_new', 'Usulan lembur baru',
                    "{$submitter->name}: lembur {$date} ".self::time($first->start_time).'–'.self::time($first->end_time)." untuk {$count} orang.",
                    ['request_id' => $first->id, 'batch_id' => $first->batch_id]);
            }
        }

        foreach ($created as $request) {
            if ($request->employee_id !== $submitter->id) {
                MobileNotification::toEmployee($request->employee, 'overtime_submitted', 'Lembur diajukan',
                    "{$submitter->name} mengajukan lembur Anda {$date} ".self::time($request->start_time).'–'.self::time($request->end_time).'.',
                    ['request_id' => $request->id]);
            }
        }
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, string>
     */
    private function groupNames(array $employeeIds, Carbon $date): array
    {
        $day = $date->toDateString();

        return DB::table('work_group_members')
            ->join('work_groups', 'work_groups.id', '=', 'work_group_members.work_group_id')
            ->whereIn('work_group_members.employee_id', $employeeIds)
            ->whereDate('work_group_members.start_date', '<=', $day)
            ->where(fn ($query) => $query->whereNull('work_group_members.end_date')->orWhereDate('work_group_members.end_date', '>=', $day))
            ->orderBy('work_groups.name')
            ->get(['work_group_members.employee_id', 'work_groups.name'])
            ->groupBy('employee_id')
            ->map(fn ($rows) => $rows->pluck('name')->unique()->implode(', '))
            ->all();
    }

    public static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));

        return mb_strtoupper(mb_substr($words[0] ?? '', 0, 1).mb_substr($words[1] ?? '', 0, 1));
    }

    public static function time(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 5);
    }
}
