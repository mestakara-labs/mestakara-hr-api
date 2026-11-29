<?php

namespace App\Services\Account;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\EmployeeActiveStatus;
use App\Models\Employee;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Employee\EmployeeIdentity;
use App\Support\LocalTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * KARYAWAN YANG DIKELOLA akun Admin Sub Unit (menu Manajemen Role, hanya Superadmin).
 *
 *   options()          semua karyawan aktif + level BRM, punya akun mobile?, id akun role-nya
 *   idsOf()            id karyawan dikelola satu akun
 *   replace()          ganti seluruh daftar (min. 1, hanya karyawan aktif), dicatat di log audit
 *   summaryOf()        { total, in_sub_unit, other_sub_units } untuk UserAccountResource
 *   removeEmployee()   karyawan dinonaktifkan -> keluar dari semua daftar
 *
 * Karyawan dimutasi tetap di daftar; karyawan aktif baru TIDAK ditambahkan otomatis.
 */
class ManagedEmployeeService
{
    public const SUPERADMIN_MESSAGE = 'Superadmin mengelola semua karyawan.';

    public const REQUIRED_MESSAGE = 'Pilih minimal satu karyawan yang dikelola.';

    public const ACTIVE_ONLY_MESSAGE = 'Hanya karyawan aktif yang bisa dikelola.';

    /** Relasi yang dibaca summaryOf(). */
    public const RELATIONS = ['managedEmployees.activeAssignments.position'];

    /**
     * Pilihan karyawan untuk form akun role & checklist karyawan dikelola: semua karyawan aktif, tanpa halaman.
     *
     * @return list<array{employee: array<string, mixed>, email: ?string, brm_level: ?string, has_mobile_account: bool, admin_account_id: ?string}>
     */
    public function options(): array
    {
        $today = LocalTime::today();

        return Employee::query()
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->with([...EmployeeIdentity::RELATIONS, 'user'])
            ->orderBy('name')
            ->get()
            ->map(function (Employee $employee) use ($today) {
                $brmLevel = $employee->mainAssignment($today)?->position?->brm_level;

                return [
                    'employee' => EmployeeIdentity::of($employee, $today),
                    // Email akun mobile (= email akun role nantinya), atau email karyawan kalau belum punya akun.
                    'email' => $employee->user?->email ?? $employee->email,
                    'brm_level' => $brmLevel === null ? null : "BRM {$brmLevel}",
                    'has_mobile_account' => $employee->user !== null && $employee->user->is_active,
                    'admin_account_id' => $employee->user?->role === null ? null : $employee->user->id,
                ];
            })
            ->all();
    }

    /** @return list<string> */
    public function idsOf(User $account): array
    {
        $this->ensureManagesList($account);

        return $account->managedEmployees()->orderBy('employees.name')->pluck('employees.id')->all();
    }

    /**
     * Ganti seluruh daftar karyawan dikelola.
     *
     * @param  list<string>  $employeeIds
     * @param  string  $errorField  nama isian di pesan 422 (form tambah akun memakai managed_employee_ids)
     */
    public function replace(User $account, array $employeeIds, bool $audit = true, string $errorField = 'employee_ids'): void
    {
        $this->ensureManagesList($account);
        $employeeIds = $this->validIds($employeeIds, $errorField);

        DB::transaction(function () use ($account, $employeeIds, $audit) {
            $before = $account->managedEmployees()->pluck('employees.id')->all();
            $account->managedEmployees()->sync($employeeIds);

            $added = array_values(array_diff($employeeIds, $before));
            $removed = array_values(array_diff($before, $employeeIds));
            if ($audit && ($added !== [] || $removed !== [])) {
                AuditLogger::record(AuditAction::Updated, AuditEntity::User, $account->id, $account->name, [
                    AuditLogger::change('karyawan_dikelola', count($before).' karyawan', count($employeeIds).' karyawan'),
                    AuditLogger::change('karyawan_dikelola_ditambah', null, $this->names($added)),
                    AuditLogger::change('karyawan_dikelola_dikeluarkan', null, $this->names($removed)),
                ]);
            }
        });
    }

    /**
     * Daftar bawaan saat akun menjadi Admin Sub Unit: semua karyawan aktif yang punya jabatan berjalan di sub unit itu.
     *
     * @return list<string>
     */
    public function defaultIdsFor(string $subUnitId): array
    {
        return Employee::query()
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->whereHas('activeAssignments', fn ($query) => $query->where('sub_unit_id', $subUnitId))
            ->pluck('id')
            ->all();
    }

    /** Kosongkan daftar (akun jadi Superadmin / peran dicabut). */
    public function clear(User $account): void
    {
        $account->managedEmployees()->detach();
    }

    /**
     * Ringkasan daftar untuk UserAccountResource; null untuk akun yang tidak punya daftar (Superadmin).
     * Butuh relasi managedEmployees.activeAssignments.position supaya tidak N+1 (lihat RELATIONS).
     *
     * @return array{total: int, in_sub_unit: int, other_sub_units: int}|null
     */
    public static function summaryOf(User $account): ?array
    {
        if (! self::hasList($account)) {
            return null;
        }

        $employees = $account->managedEmployees;
        $inSubUnit = $employees->filter(fn (Employee $employee) => $employee->mainAssignment()?->sub_unit_id === $account->sub_unit_id)->count();

        return [
            'total' => $employees->count(),
            'in_sub_unit' => $inSubUnit,
            'other_sub_units' => $employees->count() - $inSubUnit,
        ];
    }

    /** Karyawan dinonaktifkan: keluarkan dari semua daftar karyawan dikelola. */
    public function removeEmployee(Employee $employee): void
    {
        DB::table('admin_account_managed_employees')->where('employee_id', $employee->id)->delete();
    }

    /** Akun ini punya daftar karyawan dikelola (Admin Sub Unit)? */
    public static function hasList(User $account): bool
    {
        return $account->role !== null && $account->role->needsSubUnit();
    }

    private function ensureManagesList(User $account): void
    {
        if (! self::hasList($account)) {
            throw ValidationException::withMessages(['employee_ids' => self::SUPERADMIN_MESSAGE]);
        }
    }

    /**
     * Id unik, minimal satu, semuanya karyawan aktif. Gagal = 422 errors.employee_ids.
     *
     * @param  list<string>  $employeeIds
     * @return list<string>
     */
    private function validIds(array $employeeIds, string $errorField): array
    {
        $employeeIds = array_values(array_unique(array_filter($employeeIds, 'is_string')));
        if ($employeeIds === []) {
            throw ValidationException::withMessages([$errorField => self::REQUIRED_MESSAGE]);
        }

        $activeCount = Employee::query()
            ->whereKey($employeeIds)
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->count();
        if ($activeCount !== count($employeeIds)) {
            throw ValidationException::withMessages([$errorField => self::ACTIVE_ONLY_MESSAGE]);
        }

        return $employeeIds;
    }

    /** @param  list<string>  $employeeIds */
    private function names(array $employeeIds): ?string
    {
        if ($employeeIds === []) {
            return null;
        }

        return Employee::query()->whereKey($employeeIds)->orderBy('name')->pluck('name')->implode(', ');
    }
}
