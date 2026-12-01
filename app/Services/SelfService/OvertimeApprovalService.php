<?php

namespace App\Services\SelfService;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\EmployeeCategory;
use App\Enums\OvertimeType;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Models\User;
use App\Services\Attendance\OvertimeCost;
use App\Services\Attendance\OvertimeRules;
use App\Services\Audit\AuditLogger;
use App\Services\Employee\EmployeeIdentity;
use App\Support\LocalTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * APPROVAL LEMBUR (desain v2 Bagian C): pengajuan lembur dari aplikasi (self_service_requests type=overtime).
 *
 *   - jam diajukan = start_time / end_time; jam disetujui = approved_start_time / approved_end_time (null sebelum disetujui)
 *   - biaya dihitung OvertimeCost; saat disetujui biaya & tarif disimpan
 *   - angka biaya hanya untuk pemilik upah.kelola ($withPay)
 */
class OvertimeApprovalService
{
    public const REJECT_REASONS = ['not_needed', 'no_clock_out', 'too_late', 'other'];

    /** Nilai saringan status[]: disetujui yang lemburnya sudah diganti data lebih baru. */
    public const STATUS_REPLACED = 'replaced';

    public const RELATIONS = [
        'employee.wageSchemes', 'submitter.assignments.position', 'supervisorDecider.employee', 'hrDecider', 'adjuster.employee',
        'overtimeEntry.replacer.employee', 'overtimeEntry.replacementEntry.selfServiceRequest',
    ];

    public const SORTS = ['employee', 'date', 'approved_cost', 'submitted_at'];

    public function __construct(
        private SelfServicePresenter $presenter,
        private SelfServiceService $service,
        private SelfServiceRequestQuery $columns,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  date_from, date_to, status[], search, sub_unit_id, division_id, work_group_id,
     *                                         placement_object_id + saringan judul kolom (SelfServiceRequestQuery::applyColumnFilters)
     * @return Builder<SelfServiceRequest>
     */
    public function query(array $filters): Builder
    {
        $assignment = function (Builder $query, callable $extra) {
            $query->whereExists(function (QueryBuilder $inner) use ($extra) {
                $inner->select(DB::raw(1))
                    ->from('position_assignments')
                    ->whereColumn('position_assignments.employee_id', 'self_service_requests.employee_id')
                    ->whereRaw('DATE(position_assignments.start_date) <= DATE(self_service_requests.start_date)')
                    ->where(fn (QueryBuilder $end) => $end->whereNull('position_assignments.end_date')
                        ->orWhereRaw('DATE(position_assignments.end_date) >= DATE(self_service_requests.start_date)'));
                $extra($inner);
            });
        };
        $search = trim((string) ($filters['search'] ?? ''));

        $query = SelfServiceRequest::query()
            ->where('type', SelfServiceType::Overtime->value)
            ->where('status', '!=', SelfServiceStatus::Cancelled->value)
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('start_date', '>=', $from))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('start_date', '<=', $to))
            ->when(($filters['status'] ?? []) !== [], fn (Builder $query) => $this->whereStatus($query, (array) $filters['status']))
            ->when($filters['sub_unit_id'] ?? null, fn (Builder $query, string $id) => $assignment($query, fn (QueryBuilder $inner) => $inner->where('position_assignments.sub_unit_id', $id)))
            ->when($filters['division_id'] ?? null, fn (Builder $query, string $id) => $assignment($query, fn (QueryBuilder $inner) => $inner
                ->whereIn('position_assignments.position_id', DB::table('positions')->select('id')->where('division_id', $id))))
            ->when($filters['placement_object_id'] ?? null, fn (Builder $query, string $id) => $assignment($query, fn (QueryBuilder $inner) => $inner->where('position_assignments.placement_object_id', $id)))
            ->when($filters['work_group_id'] ?? null, fn (Builder $query, string $groupId) => $query->whereExists(fn (QueryBuilder $member) => $member
                ->select(DB::raw(1))
                ->from('work_group_members')
                ->whereColumn('work_group_members.employee_id', 'self_service_requests.employee_id')
                ->where('work_group_members.work_group_id', $groupId)
                ->whereRaw('DATE(work_group_members.start_date) <= DATE(self_service_requests.start_date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('work_group_members.end_date')
                    ->orWhereRaw('DATE(work_group_members.end_date) >= DATE(self_service_requests.start_date)'))))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('employee', fn (Builder $employee) => $employee
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhere('nik', 'like', "%{$search}%")
                    ->orWhere('registration_number', 'like', "%{$search}%"))));

        return $this->columns->applyColumnFilters($query, $filters);
    }

    /**
     * Saringan status. "approved" = disetujui yang MASIH BERLAKU; "replaced" = disetujui yang lemburnya sudah diganti
     * data lebih baru. Keduanya boleh digabung (= semua yang disetujui).
     *
     * @param  Builder<SelfServiceRequest>  $query
     * @param  list<string>  $statuses
     */
    private function whereStatus(Builder $query, array $statuses): void
    {
        $replacedEntries = OvertimeEntry::onlyReplaced()->select('id');
        $others = array_values(array_diff($statuses, [SelfServiceStatus::Approved->value, self::STATUS_REPLACED]));

        $query->where(function (Builder $status) use ($statuses, $others, $replacedEntries) {
            if ($others !== []) {
                $status->orWhereIn('status', $others);
            }
            if (in_array(SelfServiceStatus::Approved->value, $statuses, true)) {
                $status->orWhere(fn (Builder $approved) => $approved->where('status', SelfServiceStatus::Approved->value)
                    ->where(fn (Builder $active) => $active->whereNull('overtime_entry_id')->orWhereNotIn('overtime_entry_id', $replacedEntries)));
            }
            if (in_array(self::STATUS_REPLACED, $statuses, true)) {
                $status->orWhere(fn (Builder $replaced) => $replaced->where('status', SelfServiceStatus::Approved->value)
                    ->whereIn('overtime_entry_id', $replacedEntries));
            }
        });
    }

    /**
     * @param  Builder<SelfServiceRequest>  $query
     * @return Builder<SelfServiceRequest>
     */
    public function sorted(Builder $query, string $sort): Builder
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        match (ltrim($sort, '-')) {
            'employee' => $query->orderBy(Employee::query()->select('name')->whereColumn('employees.id', 'self_service_requests.employee_id'), $direction),
            'date' => $query->orderBy('start_date', $direction)->orderBy('start_time', $direction),
            // Belum disetujui (biaya null) selalu di bawah.
            'approved_cost' => $query->orderByRaw('approved_cost IS NULL')->orderBy('approved_cost', $direction),
            default => $query->orderBy('submitted_at', $direction),
        };

        return $query->orderByDesc('submitted_at')->orderBy('self_service_requests.id');
    }

    /** @return array<string, mixed> */
    public function item(SelfServiceRequest $request, bool $withPay, ?OvertimeCost $cost = null): array
    {
        $cost ??= OvertimeCost::make();
        $request->loadMissing([...self::RELATIONS, ...EmployeeIdentity::relationsVia()]);
        $date = $request->start_date->toDateString();
        $requestedMinutes = OvertimeRules::minutes(self::time($request->start_time), self::time($request->end_time));
        $baseSalary = $cost->baseSalary($request->employee, $date);
        $requestedCost = $request->requested_cost ?? $cost->cost($baseSalary, $requestedMinutes, EmployeeCategory::of($request->employee));
        $approvedCost = $request->status === SelfServiceStatus::Approved ? ($request->approved_cost ?? $cost->cost($baseSalary, $this->approvedMinutes($request), EmployeeCategory::of($request->employee))) : null;
        $schedule = Schedule::query()->with('shift')->where('employee_id', $request->employee_id)->whereDate('work_date', $date)->whereNotNull('shift_id')->first();
        $clockOut = AttendanceDay::query()->where('employee_id', $request->employee_id)->whereDate('date', $date)->value('clock_out_at');
        $pay = fn (?int $value) => $withPay ? $value : null;

        return [
            'id' => $request->id,
            'number' => $request->number,
            'submitted_at' => LocalTime::isoInstant($request->submitted_at),
            'employee' => EmployeeIdentity::of($request->employee, $date),
            'date' => $date,
            'requested' => ['start' => self::time($request->start_time), 'end' => self::time($request->end_time), 'duration_minutes' => $requestedMinutes],
            'approved' => $request->status !== SelfServiceStatus::Approved ? null : [
                'start' => self::time($request->approved_start_time ?? $request->start_time),
                'end' => self::time($request->approved_end_time ?? $request->end_time),
                'duration_minutes' => $this->approvedMinutes($request),
            ],
            'clock_out_at' => $clockOut === null ? null : Carbon::parse($clockOut)->format('H:i'),
            'shift' => $schedule?->shift === null ? null : [
                'code' => $schedule->shift->code,
                'name' => $schedule->shift->name,
                'start' => $schedule->planned_start?->format('H:i'),
                'end' => $schedule->planned_end?->format('H:i'),
            ],
            'hourly_rate' => $pay($request->hourly_rate ?? $cost->hourlyRate($baseSalary)),
            'requested_cost' => $pay($requestedCost),
            'approved_cost' => $pay($approvedCost),
            'cost_difference' => $pay($approvedCost === null || $requestedCost === null ? null : $approvedCost - $requestedCost),
            'reason' => $request->reason,
            // Uraian disetujui (null = sama dengan reason).
            'approved_description' => $request->approved_description,
            // Lembur kolektif dari aplikasi: kiriman & Mandor pengaju (data lama: karyawan itu sendiri).
            'batch_id' => $request->batch_id ?? $request->id,
            'submitted_by' => ($submitter = $request->submitter ?? $request->employee) === null ? null : [
                'id' => $submitter->id,
                'name' => $submitter->name,
                'position_title' => $submitter->mainAssignment($request->start_date)?->position?->title,
            ],
            'supervisor' => $this->presenter->supervisorOf($request),
            'status' => $request->status->value,
            'is_adjusted' => $request->adjusted_at !== null,
            'replaced' => $this->replaced($request),
        ];
    }

    /**
     * Lembur disetujui yang sudah DIGANTI data lebih baru (unggah, tambah / ubah manual, pengajuan lain, rekomendasi):
     * status tetap approved, tetapi tidak lagi dihitung di rekap, upah, maupun biaya disetujui. null = masih berlaku.
     *
     * @return array{replaced_at: string, by_source: string, by: array{id: string, name: string}|null, by_number: string|null}|null
     */
    private function replaced(SelfServiceRequest $request): ?array
    {
        $entry = $request->status === SelfServiceStatus::Approved ? $request->overtimeEntry : null;
        if ($entry === null || ! $entry->isReplaced()) {
            return null;
        }

        return [
            'replaced_at' => $entry->replaced_at->toIso8601String(),
            'by_source' => $entry->replaced_by_source->value,
            'by' => $entry->replacer === null ? null : ['id' => $entry->replacer->id, 'name' => $entry->replacer->employee?->name ?? $entry->replacer->name],
            'by_number' => $entry->replacementEntry?->selfServiceRequest?->number,
        ];
    }

    /** @return array<string, mixed> */
    public function detail(SelfServiceRequest $request, bool $withPay): array
    {
        $cost = OvertimeCost::make();
        $item = $this->item($request, $withPay, $cost);
        $baseSalary = $cost->baseSalary($request->employee, $request->start_date);
        $calculation = fn (int $minutes) => $withPay ? $cost->calculation($baseSalary, $minutes, EmployeeCategory::of($request->employee)) : null;

        return [
            ...$item,
            'calculation' => [
                'requested' => $calculation($item['requested']['duration_minutes']),
                'approved' => $item['approved'] === null ? null : $calculation($item['approved']['duration_minutes']),
            ],
            'timeline' => $this->presenter->timeline($request),
            'adjustment' => $request->adjusted_at === null ? null : [
                'reason' => $request->adjustment_reason,
                'note_for_employee' => $request->note_for_employee,
                'adjusted_by' => $request->adjuster === null ? null : ['id' => $request->adjuster->id, 'name' => $request->adjuster->employee?->name ?? $request->adjuster->name],
                'adjusted_at' => $request->adjusted_at->toIso8601String(),
            ],
            'reject' => $request->status !== SelfServiceStatus::Rejected ? null : [
                'reason_code' => $request->reject_reason_code,
                'reason' => $request->reject_reason ?? $request->supervisor_reason,
            ],
        ];
    }

    /**
     * Hitung tanpa menyimpan (form Sesuaikan Lembur). 422 bila start ≥ end atau end melewati absen pulang.
     *
     * @return array<string, mixed>
     */
    public function calculate(SelfServiceRequest $request, string $start, string $end, bool $withPay): array
    {
        $cost = OvertimeCost::make();
        $minutes = $this->checkedMinutes($request, $start, $end, $cost);
        $baseSalary = $cost->baseSalary($request->employee, $request->start_date);
        $requestedCost = $cost->cost($baseSalary, OvertimeRules::minutes(self::time($request->start_time), self::time($request->end_time)), EmployeeCategory::of($request->employee));
        $approvedCost = $cost->cost($baseSalary, $minutes, EmployeeCategory::of($request->employee));

        return [
            'duration_minutes' => $minutes,
            'calculation' => $withPay ? $cost->calculation($baseSalary, $minutes, EmployeeCategory::of($request->employee)) : null,
            'cost' => $withPay ? $approvedCost : null,
            'cost_difference' => $withPay && $approvedCost !== null && $requestedCost !== null ? $approvedCost - $requestedCost : null,
        ];
    }

    /**
     * Setujui (apa adanya, atau disesuaikan bila jam / uraian berbeda dari diajukan; izin lembur.sesuaikan diperiksa
     * controller). Uraian semula tetap di reason; uraian disetujui di approved_description.
     */
    public function approve(SelfServiceRequest $request, ?string $start, ?string $end, ?string $adjustmentReason, ?string $noteForEmployee, User $user, ?string $description = null): SelfServiceRequest
    {
        $cost = OvertimeCost::make();
        $requestedStart = self::time($request->start_time);
        $requestedEnd = self::time($request->end_time);
        $start ??= $requestedStart;
        $end ??= $requestedEnd;
        $description = blank($description) ? null : trim($description);
        $descriptionChanged = $description !== null && $description !== trim((string) $request->reason);
        $adjusted = $start !== $requestedStart || $end !== $requestedEnd || $descriptionChanged;
        if ($adjusted && blank($adjustmentReason)) {
            throw ValidationException::withMessages(['adjustment_reason' => 'Alasan penyesuaian wajib diisi']);
        }

        $minutes = $adjusted ? $this->checkedMinutes($request, $start, $end, $cost) : $this->checkedMinutes($request, $start, $end, $cost, roundDown: false);
        $this->ensureWithinLimits($request, $start, $end, $minutes, $cost);
        $baseSalary = $cost->baseSalary($request->employee, $request->start_date);
        $requestedMinutes = OvertimeRules::minutes($requestedStart, $requestedEnd);
        // Jam disimpan sesuai durasi yang dibulatkan (mulai tetap, selesai = mulai + durasi).
        $approvedEnd = Carbon::parse("2000-01-01 {$start}")->addMinutes($minutes)->format('H:i');

        $before = $request->status;
        $approved = $this->service->approveOvertime($request, $start, $approvedEnd, [
            'approved_start_time' => $start,
            'approved_end_time' => $approvedEnd,
            'approved_minutes' => $minutes,
            'approved_description' => $descriptionChanged ? $description : null,
            'hourly_rate' => $cost->hourlyRate($baseSalary),
            'requested_cost' => $cost->cost($baseSalary, $requestedMinutes, EmployeeCategory::of($request->employee)),
            'approved_cost' => $cost->cost($baseSalary, $minutes, EmployeeCategory::of($request->employee)),
            'adjustment_reason' => $adjusted ? $adjustmentReason : null,
            'adjusted_by' => $adjusted ? $user->id : null,
            'adjusted_at' => $adjusted ? now() : null,
        ], $noteForEmployee);

        AuditLogger::record($adjusted ? AuditAction::Adjusted : AuditAction::Approved, AuditEntity::OvertimeRequest, $request->id, $this->label($request), array_values(array_filter([
            AuditLogger::change('status', $before->value, SelfServiceStatus::Approved->value),
            AuditLogger::change('jam', "{$requestedStart}–{$requestedEnd}", "{$start}–{$approvedEnd}"),
            AuditLogger::change('durasi (menit)', $requestedMinutes, $minutes),
            $descriptionChanged ? AuditLogger::change('uraian', $request->reason, $description) : null,
            $adjusted ? AuditLogger::change('alasan penyesuaian', null, $adjustmentReason) : null,
        ])));

        return $approved;
    }

    public function reject(SelfServiceRequest $request, string $reasonCode, string $reason, ?string $noteForEmployee): SelfServiceRequest
    {
        $this->ensureOvertime($request);
        $before = $request->status;
        $rejected = $this->service->reject($request, $reasonCode, $reason, $noteForEmployee);
        AuditLogger::record(AuditAction::Rejected, AuditEntity::OvertimeRequest, $request->id, $this->label($request), [
            AuditLogger::change('status', $before->value, SelfServiceStatus::Rejected->value),
            AuditLogger::change('alasan', null, $reason),
        ]);

        return $rejected;
    }

    /**
     * Ringkasan per status + biaya disetujui per sub unit / status kepegawaian / bidang / objek penempatan.
     *
     * @param  Collection<int, SelfServiceRequest>  $requests
     * @return array<string, mixed>
     */
    public function summary(Collection $requests, bool $withPay): array
    {
        $cost = OvertimeCost::make();
        $byStatus = [];
        foreach (['pending_supervisor', 'pending_hr', 'approved', 'rejected'] as $status) {
            $byStatus[$status] = ['count' => 0, 'minutes' => 0, 'estimated_cost' => $withPay ? 0 : null];
        }
        $approvedRows = [];
        $adjusted = ['count' => 0, 'minutes_diff' => 0, 'cost_diff' => $withPay ? 0 : null];
        // Lembur disetujui yang sudah diganti data lebih baru: tetap dihitung jumlahnya, tetapi tidak di biaya disetujui.
        $replacedEntryIds = OvertimeEntry::onlyReplaced()
            ->whereIn('id', collect($requests)->pluck('overtime_entry_id')->filter()->values()->all())
            ->pluck('id')
            ->flip();

        foreach ($requests as $request) {
            $status = $request->status->value;
            if (! isset($byStatus[$status])) {
                continue;
            }
            $date = $request->start_date->toDateString();
            $isApproved = $request->status === SelfServiceStatus::Approved;
            $minutes = $isApproved ? $this->approvedMinutes($request) : OvertimeRules::minutes(self::time($request->start_time), self::time($request->end_time));
            $amount = match (true) {
                $request->status === SelfServiceStatus::Rejected => 0,
                $isApproved && $request->approved_cost !== null => $request->approved_cost,
                default => $cost->cost($cost->baseSalary($request->employee, $date), $minutes, EmployeeCategory::of($request->employee)) ?? 0,
            };
            $isReplaced = $isApproved && $request->overtime_entry_id !== null && $replacedEntryIds->has($request->overtime_entry_id);
            $byStatus[$status]['count']++;
            $byStatus[$status]['minutes'] += $minutes;
            if ($withPay && ! $isReplaced) {
                $byStatus[$status]['estimated_cost'] += $amount;
            }
            if ($isApproved && $request->adjusted_at !== null) {
                $requestedMinutes = OvertimeRules::minutes(self::time($request->start_time), self::time($request->end_time));
                $adjusted['count']++;
                $adjusted['minutes_diff'] += $minutes - $requestedMinutes;
                if ($withPay) {
                    $requestedCost = $request->requested_cost ?? $cost->cost($cost->baseSalary($request->employee, $date), $requestedMinutes, EmployeeCategory::of($request->employee)) ?? 0;
                    $adjusted['cost_diff'] += $amount - $requestedCost;
                }
            }
            if ($isApproved && ! $isReplaced) {
                $approvedRows[] = ['identity' => EmployeeIdentity::of($request->employee, $date), 'minutes' => $minutes, 'cost' => $amount];
            }
        }

        $group = function (callable $key) use ($approvedRows, $withPay) {
            return collect($approvedRows)
                ->groupBy(fn (array $row) => json_encode($key($row['identity'])))
                ->map(function (Collection $rows, string $json) use ($withPay) {
                    [$id, $name] = json_decode($json, true);

                    return array_filter([
                        'id' => $id,
                        'name' => $name,
                        'minutes' => $rows->sum('minutes'),
                        'cost' => $withPay ? $rows->sum('cost') : null,
                        'count' => $rows->count(),
                    ], fn ($value, $field) => $field !== 'id' || $id !== false, ARRAY_FILTER_USE_BOTH);
                })
                ->sortByDesc(fn (array $row) => $withPay ? $row['cost'] : $row['minutes'])
                ->values();
        };

        $objects = $group(fn (array $identity) => [null, $identity['placement_object_name']]);

        return [
            'by_status' => $byStatus,
            // Lembur disetujui yang jamnya disesuaikan admin: disetujui − diajukan (negatif = hemat).
            'adjusted' => $adjusted,
            'approved_cost_by' => [
                'sub_unit' => $group(fn (array $identity) => [$identity['sub_unit']['id'] ?? null, $identity['sub_unit']['name'] ?? null])->all(),
                'employment_status' => $group(fn (array $identity) => [false, $identity['employment_status']])->all(),
                'division' => $group(fn (array $identity) => [null, $identity['division_name']])->all(),
                'placement_object' => [
                    'top' => $objects->take(5)->all(),
                    'others_count' => $objects->slice(5)->count(),
                    'others_cost' => $withPay ? $objects->slice(5)->sum('cost') : null,
                ],
            ],
        ];
    }

    public function ensureOvertime(SelfServiceRequest $request): void
    {
        abort_unless($request->type === SelfServiceType::Overtime, 404, 'Pengajuan lembur tidak ditemukan.');
    }

    public function approvedMinutes(SelfServiceRequest $request): int
    {
        return $request->approved_minutes
            ?? OvertimeRules::minutes(self::time($request->approved_start_time ?? $request->start_time), self::time($request->approved_end_time ?? $request->end_time));
    }

    /** Durasi jam disetujui (dibulatkan ke bawah per kelipatan). 422: mulai ≥ selesai, atau selesai melewati absen pulang. */
    private function checkedMinutes(SelfServiceRequest $request, string $start, string $end, OvertimeCost $cost, bool $roundDown = true): int
    {
        if ($end <= $start) {
            throw ValidationException::withMessages(['end' => 'Jam selesai harus setelah jam mulai']);
        }
        $date = $request->start_date->toDateString();
        $clockOut = AttendanceDay::query()->where('employee_id', $request->employee_id)->whereDate('date', $date)->value('clock_out_at');
        if ($clockOut !== null && Carbon::parse("{$date} {$end}")->greaterThan(Carbon::parse($clockOut))) {
            throw ValidationException::withMessages(['end' => 'Jam selesai melewati absen pulang ('.Carbon::parse($clockOut)->format('H:i').')']);
        }

        $minutes = OvertimeRules::minutes($start, $end);
        $minutes = $roundDown ? $cost->roundDownMinutes($minutes) : $minutes;
        if ($minutes <= 0) {
            throw ValidationException::withMessages(['end' => 'Durasi lembur kurang dari '.$cost->settings()->time_step_minutes.' menit']);
        }

        return $minutes;
    }

    /**
     * 422 bila total lembur hari itu / minggu itu (termasuk yang ini) melewati batas Pengaturan Lembur. Lembur jenis sama
     * yang tumpang tindih tidak dihitung: lembur itu diganti saat pengajuan ini disetujui (data terakhir berlaku).
     */
    private function ensureWithinLimits(SelfServiceRequest $request, string $start, string $end, int $minutes, OvertimeCost $cost): void
    {
        $settings = $cost->settings();
        $date = Carbon::parse($request->start_date->toDateString());
        $type = $request->details['overtime_type'] ?? OvertimeType::Regular->value;
        $range = ['date' => $date->toDateString(), 'start_time' => $start, 'end_time' => $end];
        $entries = OvertimeEntry::query()
            ->where('employee_id', $request->employee_id)
            ->whereDateBetween('date', $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), $date->copy()->endOfWeek(Carbon::SUNDAY)->toDateString())
            ->get(['date', 'start_time', 'end_time', 'overtime_type', 'duration_minutes'])
            ->reject(fn (OvertimeEntry $entry) => $entry->overtime_type->value === $type
                && $entry->date->toDateString() === $range['date']
                && OvertimeRules::overlaps($range, ['date' => $range['date'], 'start_time' => self::time($entry->start_time), 'end_time' => self::time($entry->end_time)]));
        $day = $entries->filter(fn (OvertimeEntry $entry) => $entry->date->toDateString() === $date->toDateString())->sum('duration_minutes') + $minutes;
        $week = $entries->sum('duration_minutes') + $minutes;

        if ($day > $settings->max_hours_per_day * 60) {
            throw ValidationException::withMessages(['end' => "Lembur melebihi batas {$settings->max_hours_per_day} jam per hari"]);
        }
        if ($week > $settings->max_hours_per_week * 60) {
            throw ValidationException::withMessages(['end' => "Lembur melebihi batas {$settings->max_hours_per_week} jam per minggu"]);
        }
    }

    private function label(SelfServiceRequest $request): string
    {
        return "{$request->number} {$request->employee->name}";
    }

    public static function time(mixed $value): string
    {
        return substr((string) $value, 0, 5);
    }
}
