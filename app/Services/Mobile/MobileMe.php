<?php

namespace App\Services\Mobile;

use App\Enums\Ability;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Account\ManagedEmployeeService;
use App\Support\LocalTime;

/**
 * Isi GET /mobile/me (dan `user` pada jawaban login), sesuai mobile/lib/mock/mock_db.dart MockUser.toJson():
 *
 *   { id, employee_id, name, username, email, nik, registration_number, position_name, sub_unit_name,
 *     employment_status, work_group_name, supervisor_name, device: {name, bound_at} | null,
 *     capabilities: {can_clock_self, can_clock_for_subordinates, can_approve, can_self_service, can_submit_overtime,
 *                    is_superadmin, is_sub_unit_admin},
 *     admin: null | { role, sub_unit: {id, name} | null, abilities: [..], managed_employees_count: int | null } }
 */
class MobileMe
{
    public function __construct(private EmployeeContext $context, private MobileCapabilities $capabilities) {}

    public function of(User $user): array
    {
        $employee = $user->employee;
        $main = $this->context->mainAssignment($employee);
        $device = $user->boundDevice()->first();

        return [
            'id' => $user->id,
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'username' => $user->username,
            'email' => $user->email,
            'nik' => $user->nik,
            'registration_number' => $user->registration_number,
            'position_name' => $main?->position?->title,
            'sub_unit_name' => $main?->subUnit?->name,
            'employment_status' => $employee->employment_status,
            'work_group_name' => $this->context->workGroupName($employee),
            'supervisor_name' => $this->context->supervisorName($employee),
            'device' => $device === null ? null : [
                'name' => $device->name,
                'bound_at' => LocalTime::isoInstant($device->bound_at),
            ],
            'capabilities' => [
                ...$this->capabilities->forApp($employee),
                'is_superadmin' => $user->role === UserRole::Superadmin,
                'is_sub_unit_admin' => $user->role === UserRole::AdminSubUnit,
            ],
            // Panel admin di aplikasi (akun berperan web): null untuk akun karyawan biasa.
            'admin' => $user->role === null ? null : [
                'role' => $user->role->value,
                'sub_unit' => $user->subUnit === null ? null : ['id' => $user->subUnit->id, 'name' => $user->subUnit->name],
                'abilities' => array_map(fn (Ability $ability) => $ability->value, $user->role->abilities()),
                // Jumlah karyawan dikelola (cakupan Admin Sub Unit); 0 = daftar belum diisi Superadmin. null = Superadmin.
                'managed_employees_count' => ManagedEmployeeService::hasList($user) ? $user->managedEmployees()->count() : null,
            ],
        ];
    }
}
