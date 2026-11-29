<?php

namespace Tests\Feature\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\EmploymentStatus;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\PayrollPeriod;
use App\Models\PayrollSnapshotRow;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\WellbeingNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Riwayat absensi & upah per karyawan (desain v2 Bagian F).
 */
class EmployeeHistoryTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private Employee $siti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-05 10:00:00');
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->siti = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Siti'], assignment: ['start_date' => '2026-01-01']);
        $this->workGroupWithSchedule($this->kertamanah, [$this->siti], ['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-06']);

        AttendanceEvent::query()->create([
            'employee_id' => $this->siti->id, 'event_type' => 'clock_in', 'work_date' => '2026-11-02', 'occurred_at' => '2026-11-02 07:55:00',
            'device_time' => '2026-11-02 07:55:00', 'status' => 'accepted', 'is_valid' => false, 'attendance_mode' => 'regular',
            'distance_m' => 300, 'accuracy_m' => 20, 'mood' => 'senang', 'device_name' => 'Redmi',
        ]);
        WellbeingNote::query()->create([
            'employee_id' => $this->siti->id, 'sub_unit_id' => $this->kertamanah->id, 'event_type' => 'clock_in', 'mood' => 'senang',
            'text' => 'Rahasia', 'is_anonymous' => false, 'received_date' => '2026-11-02', 'received_part_of_day' => 'pagi', 'status' => 'new',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-02', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-02 07:55:00', 'late_minutes' => 0, 'source' => AttendanceSource::Mobile->value,
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-03', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-03 08:20:00', 'late_minutes' => 20, 'source' => AttendanceSource::Mobile->value,
        ]);
    }

    public function test_attendance_calendar_records_and_day_detail(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $calendar = $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-calendar?month=2026-11")
            ->assertOk()
            ->assertJsonPath('data.has_attendance_feature', true)
            ->assertJsonPath('data.employee.sub_unit.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.summary.present', 2)
            ->assertJsonPath('data.summary.late', 1)
            ->assertJsonPath('data.summary.outside_area', 1)
            ->assertJsonPath('data.summary.absent', 1)
            ->json('data.days');
        $days = collect($calendar)->keyBy('date');
        $this->assertSame('outside_area', $days['2026-11-02']['status']);
        $this->assertSame('late', $days['2026-11-03']['status']);
        $this->assertSame('absent', $days['2026-11-04']['status']);
        $this->assertTrue($days['2026-11-05']['is_today']);
        $this->assertSame('upcoming', $days['2026-11-06']['status']);
        $this->assertSame('off', $days['2026-11-01']['status']);

        OvertimeEntry::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-03', 'start_time' => '16:00', 'end_time' => '18:30',
            'duration_minutes' => 150, 'overtime_type' => 'reguler', 'description' => 'Panen', 'source' => 'manual',
        ]);
        $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-records?date_from=2026-11-01&date_to=2026-11-05")
            ->assertOk()
            ->assertJsonPath('data.summary', [
                'work_days' => 3, 'present' => 2, 'late' => 1, 'outside_area' => 1, 'permit_sick_leave' => 0, 'absent' => 1, 'overtime_minutes' => 150,
            ])
            ->assertJsonMissingPath('data.items.0.employee')
            ->assertJsonPath('data.items.0.date', '2026-11-04');

        $detail = $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-records/2026-11-02")
            ->assertOk()
            ->assertJsonPath('data.clock_in.distance_m', 300)
            ->assertJsonPath('data.clock_in.device_name', 'Redmi')
            ->assertJsonPath('data.mood.clock_in', 'senang')
            ->assertJsonPath('data.source', 'mobile');
        $this->assertStringNotContainsString('Rahasia', $detail->getContent());

        $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-records/2026-11-10")->assertNotFound();
    }

    public function test_attendance_records_export_for_one_employee(): void
    {
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($this->kertamanah)->create(), $this->siti));

        $response = $this->get("/api/v1/employees/{$this->siti->id}/attendance-records/export?date_from=2026-11-01&date_to=2026-11-05")->assertOk();
        $this->assertStringContainsString('Daftar Kehadiran Siti 2026-11-01 sd 2026-11-05.xlsx', (string) $response->headers->get('Content-Disposition'));
        $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-records/export?date_from=2026-11-05&date_to=2026-11-01")->assertStatus(422);

        $other = $this->employeeWithAssignment(SubUnit::factory()->create());
        $this->getJson("/api/v1/employees/{$other->id}/attendance-records/export?date_from=2026-11-01&date_to=2026-11-05")->assertForbidden();
    }

    public function test_permanent_employee_has_no_attendance_feature(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $tetap = $this->employeeWithAssignment($this->kertamanah, EmploymentStatus::cases()[0]->value === EmploymentStatus::Casual->value ? EmploymentStatus::cases()[1]->value : EmploymentStatus::cases()[0]->value);
        if ($tetap->hasDailyWage()) {
            $this->markTestSkipped('Status kepegawaian pertama ternyata berupah harian.');
        }

        $this->getJson("/api/v1/employees/{$tetap->id}/attendance-calendar?month=2026-11")
            ->assertOk()
            ->assertJsonPath('data.has_attendance_feature', false)
            ->assertJsonPath('data.days', []);
    }

    public function test_payroll_history_uses_locked_snapshot_and_hides_amounts_without_payroll_ability(): void
    {
        OvertimeEntry::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-10-14', 'start_time' => '16:00', 'end_time' => '19:00',
            'duration_minutes' => 180, 'overtime_type' => 'reguler', 'description' => 'Panen', 'source' => 'manual',
        ]);
        PayrollPeriod::query()->create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked, 'locked_at' => '2026-11-02 08:30:00']);
        PayrollSnapshotRow::query()->create([
            'period' => '2026-10', 'employee_id' => $this->siti->id, 'name' => 'Siti', 'employment_status' => 'Karyawan Casual',
            'bank_name' => 'Bank Mandiri', 'account_number' => '1234567894821', 'account_name' => 'Siti Aminah', 'wage_type' => 'Harian',
            'payroll_group_name' => 'Casual Kebun', 'cost_center_code' => 'CC-01', 'base_salary' => 5000000, 'daily_rate' => 200000,
            'hke' => 22, 'present_days' => 21, 'active_days' => 31, 'calendar_days' => 31, 'base_pay' => 4200000,
            'regular_overtime_pay' => 270200, 'overtime_pay' => 270200, 'operational_allowance' => 100000, 'incentive' => 50000,
            'meal_allowance' => 315000, 'gross' => 4935200, 'bpjs' => 170000, 'deductions_total' => 170000, 'net' => 4765200,
        ]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/employees/{$this->siti->id}/payroll-history?month_from=2026-10&month_to=2026-11")
            ->assertOk()
            ->assertJsonPath('data.items.1.period', '2026-10')
            ->assertJsonPath('data.items.1.status', 'locked')
            ->assertJsonPath('data.items.1.net_pay', 4765200)
            ->assertJsonPath('data.items.1.base_pay', 4200000)
            ->assertJsonPath('data.items.1.overtime_minutes', 180)
            ->assertJsonPath('data.items.1.allowance', 150000)
            ->assertJsonPath('data.items.1.meal_allowance', 315000)
            ->assertJsonPath('data.items.0.status', 'draft')
            ->assertJsonPath('data.summary.months', 2)
            ->assertJsonPath('data.summary.total_overtime_minutes', 180)
            ->assertJsonPath('data.employee.sub_unit.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.employee.bank', ['name' => 'Bank Mandiri', 'account_masked' => '•••• 4821', 'account_holder' => 'Siti Aminah']);
        // Bulan terakhir (November, draf) belum punya skema upah di uji ini; data tetap dari periode dikunci terakhir.
        $this->getJson("/api/v1/employees/{$this->siti->id}/payroll-history?month_from=2026-10&month_to=2026-10")
            ->assertJsonPath('data.employee.daily_rate', 200000)
            ->assertJsonPath('data.employee.work_days', 22)
            ->assertJsonPath('data.employee.cost_center_code', 'CC-01')
            ->assertJsonPath('data.summary.total_present_days', 21);

        $this->getJson("/api/v1/employees/{$this->siti->id}/payroll-history/trend?year=2026")
            ->assertOk()
            ->assertJsonPath('data.months.9.period', '2026-10')
            ->assertJsonPath('data.months.9.net_pay', 4765200)
            ->assertJsonPath('data.months.9.is_estimate', false)
            ->assertJsonPath('data.months.10.is_estimate', true);

        $this->getJson("/api/v1/employees/{$this->siti->id}/payroll-history/2026-10")
            ->assertOk()
            ->assertJsonPath('data.wage_info.work_days', 22)
            ->assertJsonPath('data.earnings.0', ['label' => 'Gaji Upah', 'amount' => 4200000, 'note' => '21 hari × Rp200.000'])
            ->assertJsonPath('data.earnings.1', ['label' => 'Lembur Reguler', 'amount' => 270200, 'note' => '3 jam'])
            ->assertJsonPath('data.earnings.4', ['label' => 'Uang Makan', 'amount' => 315000, 'note' => '21 hari K × Rp15.000'])
            ->assertJsonPath('data.wage_info.active_days', 31)
            ->assertJsonPath('data.wage_info.calendar_days', 31)
            ->assertJsonPath('data.locked_at', '2026-11-02T15:30:00+07:00')
            ->assertJsonPath('data.payroll_group_name', 'Casual Kebun')
            ->assertJsonPath('data.cost_center_code', 'CC-01')
            ->assertJsonPath('data.bank.account_holder', 'Siti Aminah')
            ->assertJsonPath('data.net_pay', 4765200);
        $response = $this->get("/api/v1/employees/{$this->siti->id}/payroll-history/export?month_from=2026-10&month_to=2026-11&format=xlsx")->assertOk();
        $this->assertStringContainsString('Riwayat Upah Siti 2026-10 sd 2026-11.xlsx', (string) $response->headers->get('Content-Disposition'));

        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($this->kertamanah)->create(), $this->siti));
        $this->getJson("/api/v1/employees/{$this->siti->id}/payroll-history/2026-10")
            ->assertOk()
            ->assertJsonPath('data.net_pay', null)
            ->assertJsonPath('data.earnings.0.note', '21 hari');
        $this->get("/api/v1/employees/{$this->siti->id}/payroll-history/export")->assertForbidden();
        $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-calendar?month=2026-11")->assertOk();

        Sanctum::actingAs(User::factory()->subUnitAdmin(SubUnit::factory()->create())->create());
        $this->getJson("/api/v1/employees/{$this->siti->id}/attendance-calendar?month=2026-11")->assertForbidden();
    }
}
