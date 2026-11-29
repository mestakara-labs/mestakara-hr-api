<?php

namespace Tests\Feature\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\EmploymentStatus;
use App\Enums\UserRole;
use App\Models\AttendanceDay;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\ManualAttendance;
use App\Models\SelfServiceRequest;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Panel Admin Sub Unit & Superadmin di aplikasi (desain mobile 28 Nov 2026).
 * Hari uji: Selasa 3 Nov 2026 07:58 WIB. Shift Pagi 08:00–16:00 untuk Andi, Rina (Kertamanah) dan Wawan (Malabar).
 */
class MobileAdminTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private Employee $andi;

    private Employee $rina;

    private Employee $wawan;

    private User $sri;

    private User $hendra;

    private User $andiAccount;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-03 07:58:00', 'Asia/Jakarta'));
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $malabar = SubUnit::factory()->create(['name' => 'Kebun Malabar']);
        $sriEmployee = $this->employeeWithAssignment($this->kertamanah, EmploymentStatus::Permanent->value, ['name' => 'Sri Wahyuni'], ['start_date' => '2026-01-01']);
        $hendraEmployee = $this->employeeWithAssignment($malabar, EmploymentStatus::Permanent->value, ['name' => 'Hendra Gunawan'], ['start_date' => '2026-01-01']);
        $this->andi = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Andi Saputra'], assignment: ['start_date' => '2026-01-01']);
        $this->rina = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Rina Marlina'], assignment: ['start_date' => '2026-01-01']);
        $this->wawan = $this->employeeWithAssignment($malabar, attributes: ['name' => 'Wawan Permana'], assignment: ['start_date' => '2026-01-01']);
        $this->workGroupWithSchedule($this->kertamanah, [$this->andi, $this->rina], ['2026-11-03']);
        $this->workGroupWithSchedule($malabar, [$this->wawan], ['2026-11-03']);
        AttendanceDay::query()->create([
            'employee_id' => $this->rina->id, 'date' => '2026-11-03', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-03 07:20:00', 'late_minutes' => 0, 'source' => AttendanceSource::Mobile->value,
        ]);

        $this->sri = $this->mobileAccount($sriEmployee, ['role' => UserRole::AdminSubUnit, 'sub_unit_id' => $this->kertamanah->id]);
        // Sri mengelola karyawan Kertamanah (termasuk dirinya).
        $this->manageEmployees($this->sri, $sriEmployee, $this->andi, $this->rina);
        $this->hendra = $this->mobileAccount($hendraEmployee, ['role' => UserRole::Superadmin]);
        $this->andiAccount = $this->mobileAccount($this->andi);
    }

    private function as(User $user): static
    {
        Auth::forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($this->mobileHeaders($user, 'hp-'.$user->id));
    }

    public function test_me_exposes_admin_role_and_scope(): void
    {
        $this->as($this->sri)->getJson('/api/v1/mobile/me')
            ->assertOk()
            ->assertJsonPath('data.capabilities.is_sub_unit_admin', true)
            ->assertJsonPath('data.capabilities.is_superadmin', false)
            ->assertJsonPath('data.admin.role', 'Admin Sub Unit')
            ->assertJsonPath('data.admin.sub_unit.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.admin.managed_employees_count', 3);
        $this->as($this->hendra)->getJson('/api/v1/mobile/me')
            ->assertJsonPath('data.capabilities.is_superadmin', true)
            ->assertJsonPath('data.admin.sub_unit', null)
            ->assertJsonPath('data.admin.managed_employees_count', null);
        $this->as($this->andiAccount)->getJson('/api/v1/mobile/me')->assertJsonPath('data.admin', null);
        $this->as($this->andiAccount)->getJson('/api/v1/mobile/admin/overview')->assertForbidden();
    }

    public function test_overview_is_limited_to_the_sub_unit_of_the_admin(): void
    {
        $this->as($this->sri)->getJson('/api/v1/mobile/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.sub_unit_count', 1)
            ->assertJsonPath('data.employee_count', 3)
            ->assertJsonPath('data.today.present', 1)
            ->assertJsonPath('data.today.not_clocked', 1)
            ->assertJsonPath('data.by_sub_unit.0.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.pending.leave_requests', null);

        SelfServiceRequest::query()->create([
            'number' => 'PGJ-2611-0001', 'type' => 'permit', 'employee_id' => $this->wawan->id, 'start_date' => '2026-11-05', 'end_date' => '2026-11-05',
            'all_day' => true, 'duration_days' => 1, 'reason' => 'Keperluan keluarga', 'status' => 'pending_hr', 'submitted_at' => now(),
        ]);
        $this->as($this->hendra)->getJson('/api/v1/mobile/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.sub_unit_count', 2)
            ->assertJsonPath('data.employee_count', 5)
            ->assertJsonPath('data.today.not_clocked', 2)
            ->assertJsonPath('data.pending.leave_requests', 1)
            ->assertJsonPath('data.pending.overtime_requests', 0);
    }

    public function test_admin_clocks_in_employees_now_with_gps_and_skips_already_clocked(): void
    {
        $this->as($this->sri)->getJson('/api/v1/mobile/admin/clock-candidates?clock_type=in&status=all')
            ->assertOk()
            ->assertJsonPath('data.counts', ['not_clocked_in' => 2, 'not_clocked_out' => 1, 'all' => 3])
            ->assertJsonPath('data.items.0.name', 'Andi Saputra')
            ->assertJsonPath('data.items.0.locked', false)
            ->assertJsonPath('data.items.0.window.open', '06:00')
            ->assertJsonPath('data.items.1.name', 'Rina Marlina')
            ->assertJsonPath('data.items.1.lock_reason', 'already_clocked')
            ->assertJsonPath('data.items.1.lock_label', 'Sudah absen sendiri · 07:20');

        $this->as($this->sri)->postJson('/api/v1/mobile/admin/clock', [
            'clock_type' => 'in', 'employee_ids' => [$this->andi->id, $this->rina->id, $this->wawan->id],
            'latitude' => -6.7712, 'longitude' => 107.6103, 'accuracy_m' => 9, 'reason' => 'Tidak membawa HP',
        ])
            ->assertOk()
            ->assertJsonPath('data.created.0.name', 'Andi Saputra')
            ->assertJsonPath('data.skipped.0.reason', 'already_clocked')
            ->assertJsonPath('data.skipped.1.reason', 'not_found');

        $day = AttendanceDay::query()->where('employee_id', $this->andi->id)->firstOrFail();
        $this->assertSame('07:58', $day->clock_in_at->format('H:i'));
        $this->assertSame(AttendanceSource::Manual, $day->source);
        $manual = ManualAttendance::query()->where('employee_id', $this->andi->id)->firstOrFail();
        $this->assertSame('mobile_admin', $manual->mode);
        $this->assertSame(9, $manual->accuracy_m);
        $this->assertTrue(AuditLog::query()->where('entity_id', $manual->id)->exists());

        $this->as($this->sri)->getJson('/api/v1/mobile/admin/clock-candidates?clock_type=in')
            ->assertJsonPath('data.counts.not_clocked_in', 1)
            ->assertJsonCount(1, 'data.items');
        $this->as($this->sri)->getJson('/api/v1/mobile/admin/clock-candidates?clock_type=in&status=all')
            ->assertJsonPath('data.items.0.lock_label', 'Diabsenkan admin (Sri Wahyuni) · 07:58');
    }

    public function test_web_endpoints_are_available_under_admin_with_role_abilities(): void
    {
        $this->as($this->sri)->getJson('/api/v1/mobile/admin/attendance-records?date_from=2026-11-03&date_to=2026-11-03')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 2);
        $this->as($this->sri)->getJson('/api/v1/mobile/admin/leave-requests')->assertForbidden();
        $this->as($this->sri)->getJson('/api/v1/mobile/admin/payroll-recap?period=2026-10')->assertForbidden();

        $this->as($this->hendra)->getJson('/api/v1/mobile/admin/attendance-records?date_from=2026-11-03&date_to=2026-11-03')->assertJsonPath('data.meta.total', 3);
        $this->as($this->hendra)->getJson('/api/v1/mobile/admin/leave-requests')->assertOk();
        $this->as($this->hendra)->getJson('/api/v1/mobile/admin/overtime-requests')->assertOk();
        $this->as($this->hendra)->getJson('/api/v1/mobile/admin/overtime-recap/summary?month=2026-10')->assertOk();
        $this->as($this->hendra)->getJson('/api/v1/mobile/admin/payroll-recap?period=2026-10')
            ->assertOk()
            ->assertJsonPath('data.period', '2026-10')
            ->assertJsonPath('data.is_locked', false);
        $this->assertTrue(AuditLog::query()->where('action', 'dilihat')->where('entity_id', '2026-10')->exists());
        $this->as($this->hendra)->get('/api/v1/mobile/admin/payroll-recap/pdf?period=2026-10')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertTrue(AuditLog::query()->where('action', 'diunduh')->where('entity_id', '2026-10')->exists());
    }

    public function test_leave_requests_can_be_rejected_in_bulk(): void
    {
        $ids = collect([$this->andi, $this->rina])->map(fn (Employee $employee, int $index) => SelfServiceRequest::query()->create([
            'number' => 'PGJ-2611-000'.($index + 1), 'type' => 'permit', 'employee_id' => $employee->id, 'start_date' => '2026-11-05', 'end_date' => '2026-11-05',
            'all_day' => true, 'duration_days' => 1, 'reason' => 'Keperluan keluarga', 'status' => 'pending_hr', 'submitted_at' => now(),
        ])->id)->all();

        $this->as($this->hendra)->postJson('/api/v1/mobile/admin/leave-requests/reject-bulk', [
            'ids' => [...$ids, 'tidak-ada'], 'reason_code' => 'other', 'reason' => 'Tim kurang orang',
        ])
            ->assertOk()
            ->assertJsonPath('data.rejected', $ids)
            ->assertJsonPath('data.failed.0.id', 'tidak-ada');
        $this->assertSame(2, SelfServiceRequest::query()->where('status', 'rejected')->count());
    }
}
