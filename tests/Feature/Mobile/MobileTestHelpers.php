<?php

namespace Tests\Feature\Mobile;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\PatternSlot;
use App\Models\PatternSlotDay;
use App\Models\PositionAssignment;
use App\Models\Schedule;
use App\Models\SchedulePeriod;
use App\Models\Shift;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\WorkGroup;
use App\Models\WorkGroupMember;
use App\Models\WorkPattern;
use App\Services\Mobile\MobileTokenService;
use Illuminate\Support\Carbon;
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
        $employee = Employee::factory()->active()->create([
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

    /**
     * Regu dengan anggota, shift (bawaan Pagi 08:00–16:00, toleransi 10 mnt, jendela masuk 120 mnt, pulang 240 mnt),
     * dan jadwal untuk tanggal-tanggal itu.
     *
     * @param  list<Employee>  $members
     * @param  list<string>  $dates
     * @param  list<AttendanceLocation>  $locations
     */
    protected function workGroupWithSchedule(SubUnit $subUnit, array $members, array $dates, array $locations = [], string $start = '08:00', string $end = '16:00'): WorkGroup
    {
        static $sequence = 0;
        $sequence++;
        $shift = Shift::query()->create([
            'code' => 'P', 'name' => "Pagi {$sequence}", 'start_time' => $start, 'end_time' => $end, 'break_minutes' => 0,
            'late_tolerance_minutes' => 10, 'checkin_window_before_minutes' => 120, 'checkout_window_after_minutes' => 240,
            'color' => '#1BAA4E',
        ]);
        $pattern = WorkPattern::query()->create(['name' => "Pola {$sequence}", 'cycle_days' => 1]);
        $slot = PatternSlot::query()->create(['work_pattern_id' => $pattern->id, 'code' => 'A', 'name' => 'A', 'sort_order' => 1, 'rotates' => false]);
        PatternSlotDay::query()->create(['pattern_slot_id' => $slot->id, 'day_index' => 1, 'shift_id' => $shift->id]);
        $group = WorkGroup::query()->create([
            'name' => "Regu Petik {$sequence}", 'sub_unit_id' => $subUnit->id, 'work_pattern_id' => $pattern->id,
            'rotation_mode' => 'Tetap', 'rotate_every_days' => 7, 'anchor_date' => '2020-01-01',
        ]);
        $group->locations()->sync(array_map(fn (AttendanceLocation $location) => $location->id, $locations));

        foreach ($members as $employee) {
            $member = $group->members()->create(['employee_id' => $employee->id, 'start_slot_id' => $slot->id, 'start_date' => '2020-01-01']);
            foreach ($dates as $date) {
                $this->scheduleDay($group, $member, $date, $shift);
            }
        }

        return $group;
    }

    /** Satu sel jadwal anggota regu (shift null = libur). */
    protected function scheduleDay(WorkGroup $group, WorkGroupMember $member, string $date, ?Shift $shift): Schedule
    {
        $period = SchedulePeriod::query()->firstOrCreate(
            ['work_group_id' => $group->id, 'month' => substr($date, 0, 7)],
            ['sub_unit_id' => $group->sub_unit_id, 'status' => 'Terbit', 'generated_at' => now()],
        );
        $start = $shift === null ? null : Carbon::parse("{$date} {$shift->startTime()}");
        $end = $shift === null ? null : Carbon::parse("{$date} {$shift->endTime()}");
        if ($end !== null && $end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        return Schedule::query()->create([
            'schedule_period_id' => $period->id, 'work_group_member_id' => $member->id, 'employee_id' => $member->employee_id,
            'work_date' => $date, 'shift_id' => $shift?->id, 'planned_start' => $start, 'planned_end' => $end,
            'slot_code' => 'A', 'generated_shift_id' => $shift?->id, 'source' => 'Generator',
        ]);
    }

    /** Lokasi absen aktif (bawaan Kebun Blok A, radius 50 m). */
    protected function location(array $attributes = []): AttendanceLocation
    {
        return AttendanceLocation::query()->create([
            'name' => 'Kebun Blok A', 'latitude' => -6.7710, 'longitude' => 107.6105, 'radius_m' => 50, 'is_active' => true,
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
