<?php

namespace App\Services\Mobile;

use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\WorkGroup;
use App\Models\WorkGroupMember;
use App\Support\LocalTime;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Data karyawan yang sering dipakai API mobile: jabatan utama, regu aktif, atasan langsung, pada satu tanggal.
 */
class EmployeeContext
{
    public function __construct(private SupervisorTree $tree) {}

    /** Penugasan utama pada tanggal itu (relasi position & subUnit dimuat). */
    public function mainAssignment(Employee $employee, ?Carbon $date = null): ?PositionAssignment
    {
        $date ??= LocalTime::today();
        $employee->loadMissing(['assignments.position', 'assignments.subUnit']);

        return $employee->mainAssignment($date);
    }

    /**
     * Regu tempat karyawan menjadi anggota aktif pada tanggal itu.
     *
     * @return Collection<int, WorkGroup>
     */
    public function workGroups(Employee|string $employee, ?Carbon $date = null): Collection
    {
        $day = ($date ?? LocalTime::today())->toDateString();
        $employeeId = $employee instanceof Employee ? $employee->id : $employee;

        return WorkGroup::query()
            ->whereIn('id', WorkGroupMember::query()
                ->where('employee_id', $employeeId)
                ->whereDate('start_date', '<=', $day)
                ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $day))
                ->select('work_group_id'))
            ->orderBy('name')
            ->get();
    }

    /** Nama regu aktif, digabung koma (null = bukan anggota regu). */
    public function workGroupName(Employee $employee, ?Carbon $date = null): ?string
    {
        $names = $this->workGroups($employee, $date)->pluck('name');

        return $names->isEmpty() ? null : $names->implode(', ');
    }

    /**
     * Atasan langsung yang berlaku pada tanggal itu.
     *
     * @return Collection<int, Employee>
     */
    public function directSupervisors(Employee $employee, ?Carbon $date = null): Collection
    {
        $ids = $this->tree->directSupervisorIdsOf($employee->id, $date ?? LocalTime::today());

        return $ids === [] ? new Collection : Employee::query()->whereKey($ids)->orderBy('name')->get();
    }

    public function supervisorName(Employee $employee, ?Carbon $date = null): ?string
    {
        $names = $this->directSupervisors($employee, $date)->pluck('name');

        return $names->isEmpty() ? null : $names->implode(', ');
    }
}
