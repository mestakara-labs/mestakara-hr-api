<?php

namespace App\Services\Attendance;

use App\Enums\EmployeeCategory;
use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Services\EmployeeStatusService;
use App\Support\SubUnitAccess;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * KARYAWAN YANG DIHITUNG dalam satu periode absensi = Casual & Daily Worker yang AKTIF minimal satu hari
 * dalam periode itu (status kepegawaian per tanggal, aturan sama dengan Periode Data).
 *
 * Admin Sub Unit: hanya karyawan yang aktif selama bertugas di sub unitnya, dan setiap karyawan membawa tanggal yang
 * boleh diakses (PeriodEmployee::canAccessOn). Data histori mengikuti sub unit PADA TANGGAL KEJADIAN.
 */
class AttendanceEmployees
{
    private const RELATIONS = [
        'activationItems.activation', 'terminationItems.termination',
        'assignments.position', 'assignments.subUnit', 'assignments.placementObject',
        'wageSchemes.payrollGroup', 'costCenterHistories.costCenter',
    ];

    /** @var EloquentCollection<array-key, Employee>|null lihat useEmployees() */
    private ?EloquentCollection $loadedEmployees = null;

    public function __construct(private EmployeeStatusService $statusService, private SubUnitAccess $access) {}

    /**
     * Pakai karyawan yang SUDAH dimuat beserta relasinya (minimal RELATIONS) untuk setiap periode, dan ingat kejadian
     * statusnya. HANYA untuk pembacaan banyak bulan dalam satu permintaan (dashboard); bawaannya karyawan dimuat ulang
     * setiap kali supaya tidak memakai data basi.
     *
     * @param  EloquentCollection<array-key, Employee>  $employees  urut nama; status apa pun (disaring di sini)
     */
    public function useEmployees(EloquentCollection $employees): static
    {
        $this->loadedEmployees = $employees;
        $this->statusService->rememberEvents();

        return $this;
    }

    /**
     * Semua karyawan yang dihitung, urut nama, dikunci dengan id karyawan. $category = hanya karyawan kategori itu
     * (status karyawan saat ini, mis. Tetap & PKWT untuk Lembur Reguler); null = Casual & Daily Worker.
     *
     * @return Collection<string, PeriodEmployee>
     */
    public function forPeriod(AttendancePeriod $period, ?EmployeeCategory $category = null): Collection
    {
        $statuses = $category === null ? EmploymentStatus::dailyWageValues() : $category->employmentStatusValues();
        $employees = $this->loadedEmployees?->filter(fn (Employee $employee) => in_array($employee->employment_status, $statuses, true))
            ?? Employee::query()
                ->with(self::RELATIONS)
                ->whereIn('employment_status', $statuses)
                ->orderBy('name')
                ->get();

        return $employees
            ->toBase()
            ->map(fn (Employee $employee) => $this->make($employee, $period))
            ->filter(fn (PeriodEmployee $item) => $item->activeDates() !== [])
            // Admin Sub Unit: hanya karyawan yang aktif minimal satu hari selama bertugas di sub unitnya.
            ->filter(fn (PeriodEmployee $item) => array_filter($item->activeDates(), $item->canAccessOn(...)) !== [])
            ->keyBy(fn (PeriodEmployee $item) => $item->employee->id);
    }

    /**
     * Pemeriksa "data karyawan ini pada tanggal itu boleh diakses akun login?" untuk satu periode.
     * Admin SDM: selalu true. Admin Sub Unit: hanya karyawan yang dihitung & tanggal bertugas di sub unitnya.
     *
     * @return Closure(string, string): bool (id karyawan, tanggal YYYY-MM-DD)
     */
    public function accessChecker(AttendancePeriod $period): Closure
    {
        if (! $this->access->isLimited()) {
            return fn (string $employeeId, string $date) => true;
        }

        $employees = $this->forPeriod($period);

        return fn (string $employeeId, string $date) => $employees->get($employeeId)?->canAccessOn($date) ?? false;
    }

    /** Satu karyawan (apa pun statusnya) dalam periode itu; tanggal aktifnya bisa kosong. */
    public function one(Employee $employee, AttendancePeriod $period): PeriodEmployee
    {
        return $this->make($employee->loadMissing(self::RELATIONS), $period);
    }

    private function make(Employee $employee, AttendancePeriod $period): PeriodEmployee
    {
        $activeDates = $this->statusService->activeDatesBetween($employee, $period->start(), $period->end());

        // Penempatan, skema, & cost center: pada tanggal acuan, atau tanggal aktif terakhir kalau sudah nonaktif sebelumnya.
        $reference = $period->referenceDate();
        $lastActive = $activeDates === [] ? null : Carbon::parse(end($activeDates));
        if ($lastActive !== null && $lastActive->lessThan($reference)) {
            $reference = $lastActive;
        }

        return new PeriodEmployee(
            $employee,
            $activeDates,
            $employee->mainAssignment($reference),
            $employee->wageSchemeOn($reference),
            $employee->costCenterOn($reference),
            $reference,
            $this->access->datesOf($employee, $period->start(), $period->end()),
        );
    }
}
