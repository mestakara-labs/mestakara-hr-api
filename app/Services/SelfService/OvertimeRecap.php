<?php

namespace App\Services\SelfService;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmployeeCategory;
use App\Enums\OvertimeType;
use App\Enums\PayrollPeriodStatus;
use App\Enums\SelfServiceStatus;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\PayrollPeriod;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\DwPay;
use App\Services\Attendance\OvertimeCost;
use App\Services\Attendance\OvertimeRules;
use App\Services\Dashboard\DashboardCache;
use App\Services\Employee\EmployeeIdentity;
use App\Services\Payroll\PayrollData;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * REKAP LEMBUR (desain v2 Bagian D & N, lembur.rekap): baris LEMBUR YANG DIBAYAR Daftar Upah = tabel overtime_entries
 * pada rentang tanggal, SEMUA sumber (mobile / import_excel / manual / rekomendasi_sistem), dirangkum per karyawan.
 * Baris dari Approval Lembur (self_service_requests.overtime_entry_id) membawa info pengajuannya (jam diajukan, atasan,
 * verifikator, disesuaikan); baris lain: diajukan = disetujui = jam entri. Pengajuan menunggu / ditolak tidak dihitung
 * (summary.pending tetap dari pengajuan). Admin Sub Unit: karyawan sub unitnya pada tanggal lembur.
 *
 * RUPIAH = Daftar Upah: per karyawan, bulan, & jenis lembur (reguler / DW), jumlahnya = regular_overtime_pay /
 * dw_overtime_pay baris Daftar Upah bulan itu (potret bila dikunci). Jumlah itu dibagi ke baris-baris lembur sebanding
 * upah per tanggalnya (rumus DwPay, menit satu tanggal dijumlah dulu; beberapa baris di tanggal yang sama dibagi menurut
 * menit), sisa pembulatan rupiah ke pecahan terbesar. Karyawan yang tidak ada di Daftar Upah (bukan Casual / DW): rumus
 * DwPay dengan skema pada tanggal lembur.
 *
 * payroll_status per karyawan: locked (semua tanggal di periode upah yang dikunci) · included (semua baris sudah baris
 * lembur Daftar Upah) · not_included (tidak terjadi lagi sejak sumbernya overtime_entries; tetap diterima saringan).
 */
class OvertimeRecap
{
    /** @var array<string, array<string, array<string, mixed>>> baris Daftar Upah per bulan (memo satu permintaan) */
    private array $payrollRows = [];

    public function __construct(private OvertimeApprovalService $approvals, private DashboardCache $cache) {}

    /**
     * Lembur yang dibayar Daftar Upah sebagai baris datar (satu baris = satu entri lembur).
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function approvedRows(array $filters): Collection
    {
        return $this->rows($this->scoped($filters));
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
                'total_cost' => $rows->contains(fn (array $row) => $row['cost'] !== null) ? $rows->sum(fn (array $row) => (int) $row['cost']) : null,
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
                    'employees_count' => $group->pluck('employee_id')->unique()->count(),
                    'overtime_count' => $group->count(),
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
        $rows = $this->rows($scoped);
        $requests = $this->approvals->query([...$scoped, 'status' => []])->where('employee_id', $employee->id)
            ->get(['id', 'status', 'start_time', 'end_time']);
        $pending = $requests->filter(fn (SelfServiceRequest $request) => in_array($request->status, [SelfServiceStatus::PendingSupervisor, SelfServiceStatus::PendingHr], true));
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
                'requested_count' => $requests->count(),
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
                'calculation' => $this->calculation($cost, $employee, $row),
                'cost' => $row['cost'],
                'approved_by' => $row['approved_by'],
                'approved_at' => $row['approved_at'],
                'supervisor' => $row['supervisor'],
                'is_adjusted' => $row['is_adjusted'],
                'source' => $row['source'],
                'overtime_type' => $row['overtime_type'],
            ])->all(),
            'pending' => [
                'count' => $pending->count(),
                'minutes' => $pending->sum(fn (SelfServiceRequest $request) => OvertimeRules::minutes(OvertimeApprovalService::time($request->start_time), OvertimeApprovalService::time($request->end_time))),
            ],
        ];
    }

    /**
     * Satu baris per entri lembur pada rentang & saringan, urut tanggal & jam mulai.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(array $filters): Collection
    {
        $entries = $this->entryQuery($filters)
            ->with(['employee.wageSchemes', ...EmployeeIdentity::relationsVia()])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get();
        if ($entries->isEmpty()) {
            return collect();
        }

        $requests = SelfServiceRequest::query()
            ->whereIn('overtime_entry_id', $entries->modelKeys())
            ->with(['supervisorDecider.employee', 'hrDecider'])
            ->get()
            ->keyBy('overtime_entry_id');
        $costs = $this->costs($entries);
        $cost = OvertimeCost::make();

        return $entries->map(function (OvertimeEntry $entry) use ($requests, $costs, $cost) {
            $date = $entry->date->toDateString();
            /** @var SelfServiceRequest|null $request */
            $request = $requests->get($entry->id);
            $approved = [
                'start' => OvertimeApprovalService::time($entry->start_time),
                'end' => OvertimeApprovalService::time($entry->end_time),
                'duration_minutes' => $entry->duration_minutes,
            ];
            $requested = $request === null ? $approved : [
                'start' => OvertimeApprovalService::time($request->start_time),
                'end' => OvertimeApprovalService::time($request->end_time),
                'duration_minutes' => OvertimeRules::minutes(OvertimeApprovalService::time($request->start_time), OvertimeApprovalService::time($request->end_time)),
            ];

            return [
                'id' => $entry->id,
                'employee_id' => $entry->employee_id,
                'identity' => EmployeeIdentity::of($entry->employee, $date),
                'date' => $date,
                'source' => $entry->source?->value,
                'overtime_type' => $entry->overtime_type->value,
                'requested' => $requested,
                'approved' => $approved,
                'requested_minutes' => $requested['duration_minutes'],
                'approved_minutes' => $entry->duration_minutes,
                'hourly_rate' => $cost->hourlyRate($cost->baseSalary($entry->employee, $date)),
                // Karyawan Tetap & PKWT: null sampai skema upahnya ada.
                'cost' => self::hasCost($entry->employee) ? ($costs[$entry->id] ?? 0) : null,
                'overtime_entry_id' => $entry->id,
                'request_id' => $request?->id,
                'approved_by' => $request?->hrDecider === null ? null : ['name' => $request->hrDecider->name],
                // Atasan yang menyetujui (pengambil keputusan tahap atasan).
                'supervisor' => $request?->supervisorDecider === null ? null
                    : ['name' => $request->supervisorDecider->employee?->name ?? $request->supervisorDecider->name],
                'approved_at' => $request?->hr_decided_at?->toIso8601String(),
                'is_adjusted' => $request?->adjusted_at !== null,
            ];
        })->values();
    }

    /**
     * Entri lembur pada rentang tanggal + saringan halaman. Saringan penugasan / regu dicocokkan PADA TANGGAL LEMBUR.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<OvertimeEntry>
     */
    private function entryQuery(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        $query = OvertimeEntry::query()
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('date', '>=', $from))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('date', '<=', $to))
            ->when($filters['employee_id'] ?? null, fn (Builder $query, string $id) => $query->where('employee_id', $id))
            ->when(($filters['managed_employee_ids'] ?? null) !== null, fn (Builder $query) => $query->whereIn('employee_id', $filters['managed_employee_ids']))
            ->when($filters['sub_unit_id'] ?? null, fn (Builder $query, string $id) => $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa->where('pa.sub_unit_id', $id)))
            ->when($filters['division_id'] ?? null, fn (Builder $query, string $id) => $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa
                ->whereIn('pa.position_id', DB::table('positions')->select('id')->where('division_id', $id))))
            ->when($filters['placement_object_id'] ?? null, fn (Builder $query, string $id) => $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa->where('pa.placement_object_id', $id)))
            ->when($filters['work_group_id'] ?? null, fn (Builder $query, string $id) => $this->whereWorkGroup($query, fn (QueryBuilder $wgm) => $wgm->where('wgm.work_group_id', $id)))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereHas('employee', fn (Builder $employee) => $employee
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhere('nik', 'like', "%{$search}%")
                    ->orWhere('registration_number', 'like', "%{$search}%"))
                ->orWhereExists(fn (QueryBuilder $request) => $request->select(DB::raw(1))
                    ->from('self_service_requests')
                    ->whereColumn('self_service_requests.overtime_entry_id', 'overtime_entries.id')
                    ->where('self_service_requests.number', 'like', "%{$search}%"))));

        if (($filters['employment_status'] ?? []) !== []) {
            $query->whereHas('employee', fn (Builder $employee) => $employee->whereIn('employment_status', (array) $filters['employment_status']));
        }
        if (($filters['division_name'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa
                ->join('positions as pd', 'pd.id', '=', 'pa.position_id')
                ->join('divisions as d', 'd.id', '=', 'pd.division_id')
                ->whereIn('d.name', $filters['division_name']));
        }
        if (($filters['position_title'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa
                ->join('positions as p', 'p.id', '=', 'pa.position_id')
                ->whereIn('p.title', $filters['position_title']));
        }
        if (($filters['sub_unit_ids'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa->whereIn('pa.sub_unit_id', $filters['sub_unit_ids']));
        }
        if (($filters['placement_object_name'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $pa) => $pa
                ->join('placement_objects as po', 'po.id', '=', 'pa.placement_object_id')
                ->whereIn('po.name', $filters['placement_object_name']));
        }
        if (($filters['work_group_name'] ?? []) !== []) {
            $this->whereWorkGroup($query, fn (QueryBuilder $wgm) => $wgm
                ->join('work_groups as wg', 'wg.id', '=', 'wgm.work_group_id')
                ->whereIn('wg.name', $filters['work_group_name']));
        }

        return $query;
    }

    /** Penugasan (alias pa) yang berjalan pada tanggal lembur dan memenuhi $extra. */
    private function whereAssignment(Builder $query, callable $extra): void
    {
        $query->whereExists(function (QueryBuilder $assignment) use ($extra) {
            $assignment->select(DB::raw(1))
                ->from('position_assignments as pa')
                ->whereColumn('pa.employee_id', 'overtime_entries.employee_id')
                ->whereRaw('DATE(pa.start_date) <= DATE(overtime_entries.date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('pa.end_date')->orWhereRaw('DATE(pa.end_date) >= DATE(overtime_entries.date)'));
            $extra($assignment);
        });
    }

    /** Keanggotaan regu (alias wgm) yang berjalan pada tanggal lembur dan memenuhi $extra. */
    private function whereWorkGroup(Builder $query, callable $extra): void
    {
        $query->whereExists(function (QueryBuilder $member) use ($extra) {
            $member->select(DB::raw(1))
                ->from('work_group_members as wgm')
                ->whereColumn('wgm.employee_id', 'overtime_entries.employee_id')
                ->whereRaw('DATE(wgm.start_date) <= DATE(overtime_entries.date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('wgm.end_date')->orWhereRaw('DATE(wgm.end_date) >= DATE(overtime_entries.date)'));
            $extra($member);
        });
    }

    /**
     * Rupiah per entri lembur = bagian dari upah lembur Daftar Upah (lihat dok kelas). Jumlah satu karyawan, satu bulan,
     * satu jenis dibagi ke SEMUA entri bulan itu (bukan hanya yang lolos saringan), jadi angka satu baris tidak berubah
     * karena saringan atau rentang tanggal.
     *
     * @param  Collection<int, OvertimeEntry>  $entries
     * @return array<string, int> [id entri => rupiah]
     */
    private function costs(Collection $entries): array
    {
        $pay = DwPay::make();
        $months = $entries->map(fn (OvertimeEntry $entry) => $entry->date->format('Y-m'))->unique()->sort()->values();
        $employees = $entries->pluck('employee', 'employee_id');
        $lockedPeriods = $this->lockedPeriods();
        $monthEntries = OvertimeEntry::query()
            ->whereIn('employee_id', $employees->keys())
            ->where('date', '>=', $months->first().'-01')
            ->where('date', '<', Carbon::parse($months->last().'-01')->addMonth()->toDateString())
            ->get(['id', 'employee_id', 'date', 'overtime_type', 'duration_minutes'])
            ->filter(fn (OvertimeEntry $entry) => $months->contains($entry->date->format('Y-m')));

        $costs = [];
        foreach ($monthEntries->groupBy(fn (OvertimeEntry $entry) => "{$entry->employee_id}|{$entry->date->format('Y-m')}|{$entry->overtime_type->value}") as $group) {
            $first = $group->first();
            $month = $first->date->format('Y-m');
            $employee = $employees->get($first->employee_id);
            if (! self::hasCost($employee)) {
                continue;
            }
            $minutesPerDate = $group->groupBy(fn (OvertimeEntry $entry) => $entry->date->toDateString())
                ->map(fn (Collection $sameDate) => (int) $sameDate->sum('duration_minutes'));

            $weights = [];
            foreach ($group as $entry) {
                $dateMinutes = $minutesPerDate[$entry->date->toDateString()];
                $scheme = $employee->wageSchemeOn($entry->date);
                $datePay = $scheme === null ? 0 : $pay->payForMinutes($scheme, $dateMinutes);
                $weights[$entry->id] = $dateMinutes > 0 ? $datePay * $entry->duration_minutes / $dateMinutes : 0;
            }

            $row = $this->payrollRows($month, isset($lockedPeriods[$month]))[$first->employee_id] ?? null;
            $target = $row === null
                ? (int) round(array_sum($weights))
                : (int) $row[$first->overtime_type === OvertimeType::DailyWorker ? 'dw_overtime_pay' : 'regular_overtime_pay'];
            $costs += self::allocate($target, array_sum($weights) > 0 ? $weights : $group->pluck('duration_minutes', 'id')->all());
        }

        return $costs;
    }

    /** Biaya lembur hanya untuk karyawan berupah harian (Casual & Daily Worker); Tetap & PKWT ditunda (null). */
    private static function hasCost(Employee $employee): bool
    {
        return EmployeeCategory::of($employee)?->isDailyWage() ?? false;
    }

    /**
     * Baris Daftar Upah satu bulan (potret bila dikunci), dari DashboardCache yang sama dengan dashboard.
     *
     * @return array<string, array<string, mixed>> dikunci id karyawan
     */
    private function payrollRows(string $month, bool $locked): array
    {
        return $this->payrollRows[$month] ??= $this->cache->remember(
            'payroll', $month, app(SubUnitAccess::class)->cacheScope(), $locked,
            fn () => PayrollData::rowsOnly(new AttendancePeriod($month), $locked),
        );
    }

    /**
     * Bagi $total rupiah sebanding bobot; sisa pembulatan ke pecahan terbesar (jumlahnya selalu tepat $total).
     *
     * @param  array<string, float|int>  $weights
     * @return array<string, int>
     */
    private static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum <= 0) {
            return array_map(fn () => 0, $weights);
        }

        $shares = [];
        $remainders = [];
        foreach ($weights as $id => $weight) {
            $exact = $total * $weight / $sum;
            $shares[$id] = (int) floor($exact);
            $remainders[$id] = $exact - $shares[$id];
        }
        arsort($remainders);
        $left = $total - array_sum($shares);
        foreach (array_keys($remainders) as $id) {
            if ($left <= 0) {
                break;
            }
            $shares[$id]++;
            $left--;
        }

        return $shares;
    }

    /**
     * Rincian "Perhitungan" (tarif × pengali) hanya bila rupiah baris persis hasil rumus itu; selain itu null
     * (mis. beberapa baris di satu tanggal, atau Daftar Upah terkunci dengan skema lama).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function calculation(OvertimeCost $cost, Employee $employee, array $row): ?array
    {
        $calculation = $cost->calculation($cost->baseSalary($employee, $row['date']), $row['approved_minutes'], EmployeeCategory::of($employee));

        return $calculation['total'] === $row['cost'] ? $calculation : null;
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
            ->when(($filters['managed_employee_ids'] ?? null) !== null, fn ($query) => $query->whereKey($filters['managed_employee_ids']))
            ->when(($filters['employment_status'] ?? []) !== [], fn ($query) => $query->whereIn('employment_status', (array) $filters['employment_status']))
            ->whereHas('assignments', fn ($assignment) => $assignment
                ->whereDate('start_date', '<=', $to->toDateString())
                ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $from->toDateString()))
                ->when($filters['sub_unit_id'] ?? null, fn ($query, string $id) => $query->where('sub_unit_id', $id))
                ->when($filters['division_id'] ?? null, fn ($query, string $id) => $query->whereIn('position_id', DB::table('positions')->select('id')->where('division_id', $id))))
            ->get(['id', 'employment_status']);
    }

    /** Admin Sub Unit selalu dibatasi ke karyawan dikelola (filter sub unit hanya menyaring di dalamnya). */
    private function scoped(array $filters): array
    {
        $filters['managed_employee_ids'] = app(SubUnitAccess::class)->managedEmployeeIds();

        return $filters;
    }

    /** @return array<string, true> */
    private function lockedPeriods(): array
    {
        return PayrollPeriod::query()->where('status', PayrollPeriodStatus::Locked)->pluck('period')->mapWithKeys(fn (string $period) => [$period => true])->all();
    }
}
