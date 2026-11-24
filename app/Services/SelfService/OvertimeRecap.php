<?php

namespace App\Services\SelfService;

use App\Enums\EmployeeActiveStatus;
use App\Enums\PayrollPeriodStatus;
use App\Enums\SelfServiceStatus;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Services\Attendance\OvertimeCost;
use App\Services\Attendance\OvertimeRules;
use App\Services\Employee\EmployeeIdentity;
use App\Support\SubUnitAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * REKAP LEMBUR (desain v2 Bagian D, lembur.rekap): HANYA lembur DISETUJUI (termasuk yang disesuaikan) dari Approval
 * Lembur, dirangkum per karyawan. Menunggu & ditolak tidak dihitung. Admin Sub Unit: karyawan sub unitnya pada tanggal
 * lembur.
 *
 * payroll_status per karyawan: locked (semua tanggal di periode upah yang dikunci) · included (sudah jadi baris lembur
 * Daftar Upah) · not_included.
 */
class OvertimeRecap
{
    public function __construct(private OvertimeApprovalService $approvals) {}

    /**
     * Lembur disetujui sebagai baris datar.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function approvedRows(array $filters): Collection
    {
        return $this->rows([...$this->scoped($filters), 'status' => SelfServiceStatus::Approved->value]);
    }

    /**
     * Per karyawan, urut sort (bawaan -total_cost). payroll_period = bulan Daftar Upah tempat lembur masuk (bulan tanggal
     * lembur terakhir). Saringan payroll_status[] diterapkan di sini (status dihitung per karyawan).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function perEmployee(array $filters): Collection
    {
        $lockedPeriods = $this->lockedPeriods();
        $sort = (string) ($filters['sort'] ?? '-total_cost');
        $direction = str_starts_with($sort, '-');

        $items = $this->approvedRows($filters)->groupBy('employee_id')->map(function (Collection $rows) use ($lockedPeriods) {
            $latest = $rows->sortByDesc('date')->first();
            $periods = $rows->map(fn (array $row) => substr($row['date'], 0, 7))->unique();

            return [
                'employee' => $latest['identity'],
                'overtime_count' => $rows->count(),
                'overtime_dates' => $rows->pluck('date')->unique()->sort()->values()->all(),
                'requested_minutes' => $rows->sum('requested_minutes'),
                'approved_minutes' => $rows->sum('approved_minutes'),
                'difference_minutes' => $rows->sum('approved_minutes') - $rows->sum('requested_minutes'),
                'hourly_rate' => $latest['hourly_rate'],
                'total_cost' => $rows->sum(fn (array $row) => (int) $row['cost']),
                'payroll_period' => substr((string) $rows->max('date'), 0, 7),
                'payroll_status' => match (true) {
                    $periods->every(fn (string $period) => isset($lockedPeriods[$period])) => 'locked',
                    $rows->every(fn (array $row) => $row['overtime_entry_id'] !== null) => 'included',
                    default => 'not_included',
                },
            ];
        })->values();
        if (($filters['payroll_status'] ?? []) !== []) {
            $items = $items->filter(fn (array $item) => in_array($item['payroll_status'], $filters['payroll_status'], true))->values();
        }

        $field = ltrim($sort, '-');
        $sorted = $items->sortBy(fn (array $item) => match ($field) {
            'total_cost' => $item['total_cost'],
            'approved_minutes' => $item['approved_minutes'],
            'overtime_count' => $item['overtime_count'],
            default => mb_strtolower((string) $item['employee']['name']),
        }, SORT_REGULAR, $direction);

        return $sorted->values();
    }

    /** @return array{overtime_count: int, requested_minutes: int, approved_minutes: int, total_cost: int} */
    public function totals(Collection $perEmployee): array
    {
        return [
            'overtime_count' => $perEmployee->sum('overtime_count'),
            'requested_minutes' => $perEmployee->sum('requested_minutes'),
            'approved_minutes' => $perEmployee->sum('approved_minutes'),
            'total_cost' => $perEmployee->sum('total_cost'),
        ];
    }

    /** @return array<string, mixed> */
    public function summary(array $filters): array
    {
        $rows = $this->approvedRows($filters);
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);
        // Rentang tanggal yang SAMA di bulan sebelumnya (1–22 Nov → 1–22 Okt), dipotong ke akhir bulan (31 Mar → 28/29 Feb).
        $previousFrom = $from->copy()->subMonthNoOverflow();
        $previousTo = $to->copy()->subMonthNoOverflow();
        $previous = $this->approvedRows([...$filters, 'date_from' => $previousFrom->toDateString(), 'date_to' => $previousTo->toDateString()]);
        $cost = $rows->sum(fn (array $row) => (int) $row['cost']);
        $previousCost = $previous->sum(fn (array $row) => (int) $row['cost']);

        $weeks = [];
        for ($week = $from->copy()->startOfWeek(Carbon::MONDAY); $week->lessThanOrEqualTo($to); $week->addWeek()) {
            $start = $week->copy()->max($from)->toDateString();
            $end = $week->copy()->endOfWeek(Carbon::SUNDAY)->min($to)->toDateString();
            $inWeek = $rows->filter(fn (array $row) => $row['date'] >= $start && $row['date'] <= $end);
            $weeks[] = ['week_start' => $start, 'week_end' => $end, 'cost' => $inWeek->sum(fn (array $row) => (int) $row['cost']), 'minutes' => $inWeek->sum('approved_minutes')];
        }

        $perEmployeeCount = $rows->countBy('employee_id');
        $active = $this->activeEmployees($filters, $from, $to);
        $byStatus = $rows->groupBy(fn (array $row) => (string) $row['identity']['employment_status']);
        $costByStatus = $active->pluck('employment_status')->filter()->unique()
            ->merge($byStatus->keys()->filter())
            ->unique()
            ->map(fn (string $status) => [
                'name' => $status,
                'cost' => ($byStatus->get($status) ?? collect())->sum(fn (array $row) => (int) $row['cost']),
                'minutes' => ($byStatus->get($status) ?? collect())->sum('approved_minutes'),
                'count' => ($byStatus->get($status) ?? collect())->count(),
            ])
            ->sortByDesc('cost')
            ->values()
            ->all();

        return [
            'total_minutes' => $rows->sum('approved_minutes'),
            'requested_minutes' => $rows->sum('requested_minutes'),
            'overtime_count' => $rows->count(),
            'total_cost' => $cost,
            'employees_count' => $perEmployeeCount->count(),
            'employees' => [
                'active_total' => $active->count(),
                'once' => $perEmployeeCount->filter(fn (int $count) => $count === 1)->count(),
                'twice' => $perEmployeeCount->filter(fn (int $count) => $count === 2)->count(),
                'three_plus' => $perEmployeeCount->filter(fn (int $count) => $count >= 3)->count(),
                'longest_minutes' => (int) $rows->max('approved_minutes'),
            ],
            'cost_by_employment_status' => $costByStatus,
            'previous_period' => [
                'date_from' => $previousFrom->toDateString(),
                'date_to' => $previousTo->toDateString(),
                'employees_count' => $previous->pluck('employee_id')->unique()->count(),
                'overtime_count' => $previous->count(),
                'total_minutes' => $previous->sum('approved_minutes'),
                'total_cost' => $previousCost,
                'change_rate' => $previousCost === 0 ? null : round(($cost - $previousCost) / $previousCost * 100, 1),
            ],
            'cost_by_sub_unit' => $rows->groupBy(fn (array $row) => $row['identity']['sub_unit']['id'] ?? '')
                ->map(fn (Collection $group) => [
                    'id' => $group->first()['identity']['sub_unit']['id'] ?? null,
                    'name' => $group->first()['identity']['sub_unit']['name'] ?? null,
                    'cost' => $group->sum(fn (array $row) => (int) $row['cost']),
                    'minutes' => $group->sum('approved_minutes'),
                ])
                ->sortByDesc('cost')
                ->values()
                ->all(),
            'cost_by_week' => $weeks,
        ];
    }

    /** @return array<string, mixed> */
    public function employee(Employee $employee, array $filters): array
    {
        $scoped = [...$this->scoped($filters), 'employee_id' => $employee->id];
        $all = $this->rows([...$scoped, 'status' => []]);
        $rows = $all->where('status', SelfServiceStatus::Approved->value)->sortBy('date')->values();
        $pending = $all->filter(fn (array $row) => in_array($row['status'], [SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value], true));
        $cost = OvertimeCost::make();
        $schedules = Schedule::query()->with('shift')->where('employee_id', $employee->id)->whereNotNull('shift_id')
            ->whereDateBetween('work_date', $filters['date_from'], $filters['date_to'])->get()
            ->keyBy(fn (Schedule $schedule) => $schedule->work_date->toDateString());
        $clockOuts = AttendanceDay::query()->where('employee_id', $employee->id)->whereNotNull('clock_out_at')
            ->whereDateBetween('date', $filters['date_from'], $filters['date_to'])->get(['date', 'clock_out_at'])
            ->mapWithKeys(fn (AttendanceDay $day) => [$day->date->toDateString() => $day->clock_out_at->format('H:i')]);

        return [
            'employee' => EmployeeIdentity::of($employee, min($filters['date_to'], now()->toDateString())),
            'summary' => [
                'overtime_count' => $rows->count(),
                'requested_minutes' => $rows->sum('requested_minutes'),
                'approved_minutes' => $rows->sum('approved_minutes'),
                'total_cost' => $rows->sum(fn (array $row) => (int) $row['cost']),
                'requested_count' => $all->count(),
            ],
            'items' => $rows->map(fn (array $row) => [
                'id' => $row['id'],
                'date' => $row['date'],
                'shift' => ($shift = $schedules->get($row['date'])?->shift) === null ? null : [
                    'code' => $shift->code,
                    'name' => $shift->name,
                    'start' => $schedules->get($row['date'])->planned_start?->format('H:i'),
                    'end' => $schedules->get($row['date'])->planned_end?->format('H:i'),
                ],
                'clock_out_at' => $clockOuts->get($row['date']),
                'requested' => $row['requested'],
                'approved' => $row['approved'],
                'calculation' => $cost->calculation($cost->baseSalary($employee, $row['date']), $row['approved_minutes']),
                'cost' => $row['cost'],
                'approved_by' => $row['approved_by'],
                'approved_at' => $row['approved_at'],
                'supervisor' => $row['supervisor'],
                'is_adjusted' => $row['is_adjusted'],
            ])->all(),
            'pending' => ['count' => $pending->count(), 'minutes' => $pending->sum('requested_minutes')],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(array $filters): Collection
    {
        $cost = OvertimeCost::make();

        return $this->approvals->query($filters)
            ->when($filters['employee_id'] ?? null, fn ($query, string $id) => $query->where('employee_id', $id))
            ->with([...OvertimeApprovalService::RELATIONS, ...EmployeeIdentity::relationsVia()])
            ->orderBy('start_date')
            ->get()
            ->map(function (SelfServiceRequest $request) use ($cost) {
                $date = $request->start_date->toDateString();
                $requestedMinutes = OvertimeRules::minutes(OvertimeApprovalService::time($request->start_time), OvertimeApprovalService::time($request->end_time));
                $approvedMinutes = $this->approvals->approvedMinutes($request);
                $baseSalary = $cost->baseSalary($request->employee, $date);

                return [
                    'id' => $request->id,
                    'employee_id' => $request->employee_id,
                    'identity' => EmployeeIdentity::of($request->employee, $date),
                    'date' => $date,
                    'status' => $request->status->value,
                    'requested' => ['start' => OvertimeApprovalService::time($request->start_time), 'end' => OvertimeApprovalService::time($request->end_time), 'duration_minutes' => $requestedMinutes],
                    'approved' => [
                        'start' => OvertimeApprovalService::time($request->approved_start_time ?? $request->start_time),
                        'end' => OvertimeApprovalService::time($request->approved_end_time ?? $request->end_time),
                        'duration_minutes' => $approvedMinutes,
                    ],
                    'requested_minutes' => $requestedMinutes,
                    'approved_minutes' => $approvedMinutes,
                    'hourly_rate' => $request->hourly_rate ?? $cost->hourlyRate($baseSalary),
                    'cost' => $request->approved_cost ?? $cost->cost($baseSalary, $approvedMinutes),
                    'overtime_entry_id' => $request->overtime_entry_id,
                    'approved_by' => $request->hrDecider === null ? null : ['name' => $request->hrDecider->name],
                    // Atasan yang menyetujui (pengambil keputusan tahap atasan).
                    'supervisor' => $request->supervisorDecider === null ? null
                        : ['name' => $request->supervisorDecider->employee?->name ?? $request->supervisorDecider->name],
                    'approved_at' => $request->hr_decided_at?->toIso8601String(),
                    'is_adjusted' => $request->adjusted_at !== null,
                ];
            });
    }

    /**
     * Karyawan aktif dalam cakupan filter halaman (sub unit, status karyawan, bidang): punya penugasan yang beririsan
     * dengan rentang dan bukan karyawan "Belum Aktif".
     *
     * @return Collection<int, Employee>
     */
    private function activeEmployees(array $filters, Carbon $from, Carbon $to): Collection
    {
        $filters = $this->scoped($filters);

        return Employee::query()
            ->where('active_status', '!=', EmployeeActiveStatus::Pending->value)
            ->when(($filters['employment_status'] ?? []) !== [], fn ($query) => $query->whereIn('employment_status', (array) $filters['employment_status']))
            ->whereHas('assignments', fn ($assignment) => $assignment
                ->whereDate('start_date', '<=', $to->toDateString())
                ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $from->toDateString()))
                ->when($filters['sub_unit_id'] ?? null, fn ($query, string $id) => $query->where('sub_unit_id', $id))
                ->when($filters['division_id'] ?? null, fn ($query, string $id) => $query->whereIn('position_id', DB::table('positions')->select('id')->where('division_id', $id))))
            ->get(['id', 'employment_status']);
    }

    /** Admin Sub Unit selalu dibatasi ke sub unitnya (filter sub unit lain = 403 di request). */
    private function scoped(array $filters): array
    {
        $access = app(SubUnitAccess::class);
        if ($access->isLimited()) {
            $filters['sub_unit_id'] = $access->subUnitId;
        }

        return $filters;
    }

    /** @return array<string, true> */
    private function lockedPeriods(): array
    {
        return PayrollPeriod::query()->where('status', PayrollPeriodStatus::Locked)->pluck('period')->mapWithKeys(fn (string $period) => [$period => true])->all();
    }
}
