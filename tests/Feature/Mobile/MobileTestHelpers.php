<?php

namespace Tests\Feature\Mobile;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Mobile\MobileTokenService;
use Illuminate\Support\Facades\DB;

/**
 * Bantuan pengujian aplikasi mobile: karyawan + penugasan, relasi atasan, akun mobile, dan token aplikasi.
 */
trait MobileTestHelpers
{
    /** Karyawan aktif dengan satu penugasan berjalan di sub unit itu. */
    protected function employeeWithAssignment(
        SubUnit $subUnit,
        string $status = EmploymentStatus::Casual->value,
        array $attributes = [],
        array $assignment = [],
    ): Employee {
        $employee = Employee::factory()->create([
            'employment_status' => $status,
            'active_status' => EmployeeActiveStatus::Active->value,
            ...$attributes,
        ]);
        PositionAssignment::factory()->create([
            'employee_id' => $employee->id,
            'sub_unit_id' => $subUnit->id,
            ...$assignment,
        ]);

        return $employee;
    }

    /** Jadikan $supervisor atasan langsung $subordinate (penugasan pertama masing-masing). */
    protected function linkSupervisor(Employee $subordinate, Employee $supervisor): void
    {
        DB::table('assignment_supervisors')->insert([
            'assignment_id' => $subordinate->assignments()->value('id'),
            'supervisor_assignment_id' => $supervisor->assignments()->value('id'),
        ]);
    }

    /** Akun tanpa peran (hanya aplikasi mobile). Kata sandi: rahasia123. */
    protected function mobileAccount(Employee $employee, array $attributes = []): User
    {
        return User::factory()->create([
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'nik' => $employee->nik,
            'registration_number' => $employee->registration_number,
            'email' => $employee->email,
            'role' => null,
            'password' => 'rahasia123',
            ...$attributes,
        ]);
    }

    /** Ikat akun ke HP dan terbitkan token aplikasi. Hasil: header Authorization siap pakai. */
    protected function mobileHeaders(User $user, string $deviceId = 'hp-1'): array
    {
        $device = UserDevice::query()->where('user_id', $user->id)->whereNull('unbound_at')->first()
            ?? UserDevice::query()->create(['user_id' => $user->id, 'device_id' => $deviceId, 'name' => 'HP Uji', 'bound_at' => now()]);
        $tokens = app(MobileTokenService::class)->issue($user, $device);

        return ['Authorization' => 'Bearer '.$tokens['access_token'], 'Accept' => 'application/json'];
    }
}
