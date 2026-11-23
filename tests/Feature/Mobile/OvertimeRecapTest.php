<?php

namespace Tests\Feature\Mobile;

use App\Models\Employee;
use App\Models\EmployeeWageScheme;
use App\Models\SelfServiceRequest;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rekap Lembur (desain v2 Bagian D): hanya lembur disetujui. Tarif 13.728/jam; 3 jam = 75.500, 1 jam = 20.600.
 */
class OvertimeRecapTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private SubUnit $malabar;

    private Employee $siti;

    private Employee $budi;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-20 10:00:00');
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->malabar = SubUnit::factory()->create(['name' => 'Kebun Malabar']);
        $this->siti = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Siti'], assignment: ['start_date' => '2026-01-01']);
        $this->budi = $this->employeeWithAssignment($this->malabar, attributes: ['name' => 'Budi'], assignment: ['start_date' => '2026-01-01']);
        foreach ([$this->siti, $this->budi] as $employee) {
            EmployeeWageScheme::query()->create([
                'employee_id' => $employee->id, 'wage_type' => 'Harian', 'base_salary' => 2_375_000, 'working_days' => 25, 'effective_date' => '2026-01-01',
            ]);
        }
    }

    private function overtime(Employee $employee, string $date, string $start, string $end, string $status = 'pending_hr'): SelfServiceRequest
    {
        $this->sequence++;

        return SelfServiceRequest::query()->create([
            'number' => sprintf('LBR-2026-11-%04d', $this->sequence), 'type' => 'overtime', 'employee_id' => $employee->id,
            'start_date' => $date, 'end_date' => $date, 'all_day' => false, 'start_time' => $start, 'end_time' => $end,
            'reason' => 'Panen', 'status' => $status, 'submitted_at' => now(), 'details' => ['overtime_type' => 'reguler'],
        ]);
    }

    public function test_recap_counts_only_approved_overtime_per_employee(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $first = $this->overtime($this->siti, '2026-11-03', '16:00', '19:00');
        $second = $this->overtime($this->siti, '2026-11-10', '16:00', '18:00');
        $budi = $this->overtime($this->budi, '2026-11-04', '16:00', '17:00');
        $this->overtime($this->siti, '2026-11-11', '16:00', '17:00');
        $rejected = $this->overtime($this->siti, '2026-11-12', '16:00', '17:00');
        $this->postJson("/api/v1/overtime-requests/{$first->id}/approve")->assertOk();
        $this->postJson("/api/v1/overtime-requests/{$second->id}/approve", ['start' => '16:00', 'end' => '17:00', 'adjustment_reason' => 'Selesai cepat'])->assertOk();
        $this->postJson("/api/v1/overtime-requests/{$budi->id}/approve")->assertOk();
        $this->postJson("/api/v1/overtime-requests/{$rejected->id}/reject", ['reason_code' => 'other', 'reason' => 'Tidak perlu'])->assertOk();

        $this->getJson('/api/v1/overtime-recap?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.meta.totals', ['overtime_count' => 3, 'requested_minutes' => 360, 'approved_minutes' => 300, 'total_cost' => 75500 + 20600 + 20600])
            ->assertJsonPath('data.items.1.employee.name', 'Siti')
            ->assertJsonPath('data.items.1.overtime_dates', ['2026-11-03', '2026-11-10'])
            ->assertJsonPath('data.items.1.difference_minutes', -60)
            ->assertJsonPath('data.items.1.hourly_rate', 13728)
            ->assertJsonPath('data.items.1.total_cost', 96100)
            ->assertJsonPath('data.items.1.payroll_status', 'included');

        $this->getJson('/api/v1/overtime-recap/summary?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.total_minutes', 300)
            ->assertJsonPath('data.employees_count', 2)
            ->assertJsonPath('data.previous_period.date_from', '2026-10-02')
            ->assertJsonPath('data.cost_by_sub_unit.0.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.cost_by_week.0.week_start', '2026-11-01');

        $this->getJson("/api/v1/overtime-recap/{$this->siti->id}?date_from=2026-11-01&date_to=2026-11-30")
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.1.is_adjusted', true)
            ->assertJsonPath('data.items.1.calculation.total', 20600)
            ->assertJsonPath('data.pending', ['count' => 1, 'minutes' => 60]);

        foreach (['xlsx', 'pdf'] as $format) {
            $response = $this->get("/api/v1/overtime-recap/export?date_from=2026-11-01&date_to=2026-11-30&format={$format}&layout=per_date")->assertOk();
            $this->assertStringContainsString("Rekap Lembur 2026-11-01 sd 2026-11-30.{$format}", (string) $response->headers->get('Content-Disposition'));
        }

        Sanctum::actingAs(User::factory()->subUnitAdmin($this->malabar)->create());
        $this->getJson('/api/v1/overtime-recap?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.employee.name', 'Budi');
        $this->getJson("/api/v1/overtime-recap?sub_unit_id={$this->kertamanah->id}")->assertForbidden();
        $this->getJson("/api/v1/overtime-recap/{$this->siti->id}")->assertForbidden();
    }
}
