<?php

namespace App\Services\SelfService;

use App\Enums\SelfServiceType;
use App\Models\Employee;
use App\Models\SelfServiceRequest;
use App\Models\User;
use App\Services\Mobile\SupervisorTree;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * QUERY APPROVAL IZIN/CUTI (web): saringan, urutan, dan nama atasan per pengajuan. Lembur tidak pernah ikut.
 * Saringan lihat App\Http\Requests\SelfService\SelfServiceRequestListRequest.
 */
class SelfServiceRequestQuery
{
    /** Jenis pengajuan di web Approval Izin/Cuti (lembur punya halaman sendiri). */
    public const WEB_TYPES = ['permit', 'leave', 'field_duty'];

    public const SORTS = ['employee', 'start_date', 'submitted_at'];

    public function __construct(private SupervisorTree $tree) {}

    /**
     * Semua saringan kecuali jenis & status (dipakai meta.counts dan kartu ringkasan).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<SelfServiceRequest>
     */
    public function base(array $filters): Builder
    {
        $search = $filters['search'] ?? null;
        $period = $filters['period'] ?? null;
        $from = $filters['date_from'] ?? null;
        $to = $filters['date_to'] ?? $from;

        $query = SelfServiceRequest::query()
            ->where('self_service_requests.type', '!=', SelfServiceType::Overtime->value)
            ->when($from === null && $period, fn (Builder $query) => $query->whereDateBetween('start_date', "{$period}-01", Carbon::parse("{$period}-01")->endOfMonth()->toDateString()))
            ->when($from, fn (Builder $query) => $query->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from))
            ->when($filters['sub_unit_id'] ?? null, fn (Builder $query, string $subUnitId) => $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment->where('pa.sub_unit_id', $subUnitId)))
            ->when($filters['division_id'] ?? null, fn (Builder $query, string $divisionId) => $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment
                ->whereIn('pa.position_id', DB::table('positions')->select('id')->where('division_id', $divisionId))))
            ->when($filters['placement_object_id'] ?? null, fn (Builder $query, string $objectId) => $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment->where('pa.placement_object_id', $objectId)))
            ->when(is_string($filters['employment_status'] ?? null) ? $filters['employment_status'] : null, fn (Builder $query, string $status) => $query->whereHas('employee', fn (Builder $employee) => $employee->where('employment_status', $status)))
            ->when($filters['work_group_id'] ?? null, fn (Builder $query, string $groupId) => $this->whereWorkGroup($query, fn (QueryBuilder $member) => $member->where('wgm.work_group_id', $groupId)))
            ->when($search, fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('employee', fn (Builder $employee) => $employee
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhere('nik', 'like', "%{$search}%")
                    ->orWhere('registration_number', 'like', "%{$search}%"))));

        return $this->applyColumnFilters($query, $filters);
    }

    /**
     * Saringan judul kolom (banyak nilai, salah satu cocok), dinilai pada tanggal mulai pengajuan (= tanggal lembur):
     * employment_status[] (bila array), position_title[], division_name[], sub_unit_ids[], placement_object_name[],
     * work_group_name[], supervisor_decision[] (approved|rejected|pending), supervisor_name[]. Dipakai juga Approval Lembur.
     *
     * @param  Builder<SelfServiceRequest>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<SelfServiceRequest>
     */
    public function applyColumnFilters(Builder $query, array $filters): Builder
    {
        if (is_array($filters['employment_status'] ?? null) && $filters['employment_status'] !== []) {
            $query->whereHas('employee', fn (Builder $employee) => $employee->whereIn('employment_status', $filters['employment_status']));
        }
        if (($filters['division_name'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment
                ->join('positions as pd', 'pd.id', '=', 'pa.position_id')
                ->join('divisions as d', 'd.id', '=', 'pd.division_id')
                ->whereIn('d.name', $filters['division_name']));
        }
        if (($filters['position_title'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment
                ->join('positions as p', 'p.id', '=', 'pa.position_id')
                ->whereIn('p.title', $filters['position_title']));
        }
        if (($filters['sub_unit_ids'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment->whereIn('pa.sub_unit_id', $filters['sub_unit_ids']));
        }
        if (($filters['placement_object_name'] ?? []) !== []) {
            $this->whereAssignment($query, fn (QueryBuilder $assignment) => $assignment
                ->join('placement_objects as po', 'po.id', '=', 'pa.placement_object_id')
                ->whereIn('po.name', $filters['placement_object_name']));
        }
        if (($filters['work_group_name'] ?? []) !== []) {
            $this->whereWorkGroup($query, fn (QueryBuilder $member) => $member
                ->join('work_groups as wg', 'wg.id', '=', 'wgm.work_group_id')
                ->whereIn('wg.name', $filters['work_group_name']));
        }
        $decisions = $filters['supervisor_decision'] ?? [];
        if ($decisions !== []) {
            $query->where(fn (Builder $decision) => $decision
                ->whereIn('supervisor_decision', array_values(array_diff($decisions, ['pending'])))
                ->when(in_array('pending', $decisions, true), fn (Builder $pending) => $pending->orWhereNull('supervisor_decision')));
        }
        if (($filters['supervisor_name'] ?? []) !== []) {
            $query->whereKey($this->idsWithSupervisorNamed((clone $query), $filters['supervisor_name']));
        }

        return $query;
    }

    /**
     * Saringan lengkap (termasuk jenis & status) + urutan.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<SelfServiceRequest>
     */
    public function query(array $filters): Builder
    {
        $query = $this->base($filters);
        $this->whereTypeAndStatus($query, $filters['type'] ?? [], $filters['status'] ?? []);

        $sort = $filters['sort'] ?? '-submitted_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        match (ltrim($sort, '-')) {
            'employee' => $query->orderBy(Employee::query()->select('name')->whereColumn('employees.id', 'self_service_requests.employee_id'), $direction),
            'start_date' => $query->orderBy('start_date', $direction),
            default => $query->orderBy('submitted_at', $direction),
        };

        return $query->orderByDesc('submitted_at')->orderBy('self_service_requests.id');
    }

    /**
     * @param  Builder<SelfServiceRequest>  $query
     * @param  list<string>  $types
     * @param  list<string>  $statuses
     * @return Builder<SelfServiceRequest>
     */
    public function whereTypeAndStatus(Builder $query, array $types, array $statuses): Builder
    {
        return $query
            ->when($types !== [], fn (Builder $query) => $query->whereIn('self_service_requests.type', $types))
            ->when($statuses !== [], fn (Builder $query) => $query->whereIn('self_service_requests.status', $statuses));
    }

    /**
     * @param  Builder<SelfServiceRequest>  $query
     * @param  list<string>  $names
     * @return list<string>
     */
    private function idsWithSupervisorNamed(Builder $query, array $names): array
    {
        $wanted = array_flip(array_map('mb_strtolower', $names));
        $rows = $query->get(['self_service_requests.id', 'employee_id', 'start_date', 'supervisor_decided_by']);
        $deciders = User::query()->with('employee')->whereKey($rows->pluck('supervisor_decided_by')->filter()->unique())->get()->keyBy('id');
        $supervisorIds = [];
        foreach ($rows as $row) {
            if ($row->supervisor_decided_by === null) {
                $supervisorIds[$row->id] = $this->tree->directSupervisorIdsOf($row->employee_id, $row->start_date);
            }
        }
        $employeeNames = Employee::query()->whereKey(array_unique(array_merge([], ...array_values($supervisorIds))))->pluck('name', 'id');

        $ids = [];
        foreach ($rows as $row) {
            $decider = $row->supervisor_decided_by === null ? null : $deciders->get($row->supervisor_decided_by);
            $rowNames = $row->supervisor_decided_by !== null
                ? [$decider?->employee?->name ?? $decider?->name ?? '-']
                : array_map(fn (string $id) => (string) $employeeNames->get($id), $supervisorIds[$row->id]);
            foreach ($rowNames as $name) {
                if (isset($wanted[mb_strtolower($name)])) {
                    $ids[] = $row->id;
                    break;
                }
            }
        }

        return $ids;
    }

    /** Penugasan (alias pa) yang berjalan pada tanggal mulai pengajuan dan memenuhi $extra. */
    private function whereAssignment(Builder $query, callable $extra): void
    {
        $query->whereExists(function (QueryBuilder $assignment) use ($extra) {
            $assignment->select(DB::raw(1))
                ->from('position_assignments as pa')
                ->whereColumn('pa.employee_id', 'self_service_requests.employee_id')
                ->whereRaw('DATE(pa.start_date) <= DATE(self_service_requests.start_date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('pa.end_date')->orWhereRaw('DATE(pa.end_date) >= DATE(self_service_requests.start_date)'));
            $extra($assignment);
        });
    }

    /** Keanggotaan regu (alias wgm) yang berjalan pada tanggal mulai pengajuan dan memenuhi $extra. */
    private function whereWorkGroup(Builder $query, callable $extra): void
    {
        $query->whereExists(function (QueryBuilder $member) use ($extra) {
            $member->select(DB::raw(1))
                ->from('work_group_members as wgm')
                ->whereColumn('wgm.employee_id', 'self_service_requests.employee_id')
                ->whereRaw('DATE(wgm.start_date) <= DATE(self_service_requests.start_date)')
                ->where(fn (QueryBuilder $end) => $end->whereNull('wgm.end_date')->orWhereRaw('DATE(wgm.end_date) >= DATE(self_service_requests.start_date)'));
            $extra($member);
        });
    }
}
