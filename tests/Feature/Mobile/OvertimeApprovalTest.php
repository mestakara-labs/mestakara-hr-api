<?php

namespace Tests\Feature\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\OvertimeSource;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\EmployeeWageScheme;
use App\Models\OvertimeEntry;
use App\Models\OvertimeSetting;
use App\Models\SelfServiceRequest;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Approval Lembur (desain v2 Bagian C). Tarif: 2.375.000 ÷ 173 = 13.728/jam; 3 jam → 5,5 jam dibayar → 75.500.
 */
class OvertimeApprovalTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private Employee $siti;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-14 10:00:00');
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->siti = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Siti'], assignment: ['start_date' => '2026-01-01']);
        $this->workGroupWithSchedule($this->kertamanah, [$this->siti], ['2026-11-12', '2026-11-13'], [], '07:00', '16:00');
        EmployeeWageScheme::query()->create([
            'employee_id' => $this->siti->id, 'wage_type' => 'Harian', 'base_salary' => 2_375_000, 'working_days' => 25, 'effective_date' => '2026-01-01',
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-12', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-12 06:55:00', 'clock_out_at' => '2026-11-12 19:05:00', 'source' => AttendanceSource::Mobile->value,
        ]);
    }

    private function overtime(array $attributes = []): SelfServiceRequest
    {
        $this->sequence++;

        return SelfServiceRequest::query()->create([
            'number' => sprintf('LBR-2026-11-%04d', $this->sequence), 'type' => 'overtime', 'employee_id' => $this->siti->id,
            'start_date' => '2026-11-12', 'end_date' => '2026-11-12', 'all_day' => false, 'start_time' => '16:00', 'end_time' => '19:00',
            'reason' => 'Persiapan acara rombongan', 'status' => 'pending_hr', 'submitted_at' => now(),
            'supervisor_decision' => 'approved', 'supervisor_decided_at' => now(), 'details' => ['overtime_type' => 'reguler'],
            ...$attributes,
        ]);
    }

    public function test_list_and_detail_show_requested_cost_and_hide_amounts_without_payroll_ability(): void
    {
        $request = $this->overtime();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/overtime-requests?date_from=2026-11-01&date_to=2026-11-30&status=pending_hr')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.requested', ['start' => '16:00', 'end' => '19:00', 'duration_minutes' => 180])
            ->assertJsonPath('data.items.0.approved', null)
            ->assertJsonPath('data.items.0.clock_out_at', '19:05')
            ->assertJsonPath('data.items.0.shift.end', '16:00')
            ->assertJsonPath('data.items.0.hourly_rate', 13728)
            ->assertJsonPath('data.items.0.requested_cost', 75500)
            ->assertJsonPath('data.items.0.employee.sub_unit.name', 'Kebun Kertamanah');

        $this->getJson("/api/v1/overtime-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.calculation.requested.first_hour.amount', 20592)
            ->assertJsonPath('data.calculation.requested.next_hours.amount', 54912)
            ->assertJsonPath('data.calculation.requested.total', 75500)
            ->assertJsonPath('data.timeline.2.step', 'Verifikasi Superadmin');

        // Pengali diubah → biaya ikut berubah (angka dari Pengaturan Lembur, tidak di-hardcode).
        OvertimeSetting::current()->update(['next_hour_multiplier' => 3]);
        $this->getJson("/api/v1/overtime-requests/{$request->id}")->assertJsonPath('data.requested_cost', 103000);

        Sanctum::actingAs(User::factory()->subUnitAdmin($this->kertamanah)->create());
        $this->getJson('/api/v1/overtime-requests')->assertForbidden();
        $this->postJson("/api/v1/overtime-requests/{$request->id}/approve", ['start' => '16:00', 'end' => '18:00', 'adjustment_reason' => 'x'])->assertForbidden();
    }

    public function test_calculate_and_adjusted_approval_creates_overtime_entry_with_approved_hours(): void
    {
        OvertimeSetting::current()->update(['time_step_minutes' => 30]);
        $request = $this->overtime();
        Sanctum::actingAs(User::factory()->create(['name' => 'Rina']));

        $this->postJson("/api/v1/overtime-requests/{$request->id}/calculate", ['start' => '16:00', 'end' => '18:45'])
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 150)
            ->assertJsonPath('data.cost', 61800)
            ->assertJsonPath('data.cost_difference', -13700);
        $this->postJson("/api/v1/overtime-requests/{$request->id}/calculate", ['start' => '16:00', 'end' => '19:30'])
            ->assertStatus(422)
            ->assertJsonPath('errors.end.0', 'Jam selesai melewati absen pulang (19:05)');

        $this->postJson("/api/v1/overtime-requests/{$request->id}/approve", ['start' => '16:00', 'end' => '18:30'])
            ->assertStatus(422)
            ->assertJsonPath('errors.adjustment_reason.0', 'Alasan penyesuaian wajib diisi');

        $this->postJson("/api/v1/overtime-requests/{$request->id}/approve", [
            'start' => '16:00', 'end' => '18:30', 'adjustment_reason' => 'Acara selesai lebih awal', 'note_for_employee' => 'Disesuaikan jam acara',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.is_adjusted', true)
            ->assertJsonPath('data.approved', ['start' => '16:00', 'end' => '18:30', 'duration_minutes' => 150])
            ->assertJsonPath('data.approved_cost', 61800)
            ->assertJsonPath('data.adjustment.adjusted_by.name', 'Rina');

        $entry = OvertimeEntry::query()->where('employee_id', $this->siti->id)->firstOrFail();
        $this->assertSame(150, $entry->duration_minutes);
        $this->assertSame(OvertimeSource::Mobile, $entry->source);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'lembur', 'action' => 'disesuaikan', 'entity_id' => $request->id]);

        $this->postJson("/api/v1/overtime-requests/{$request->id}/approve")->assertStatus(422);
    }

    public function test_reject_bulk_approve_and_summary(): void
    {
        $first = $this->overtime();
        $second = $this->overtime(['start_date' => '2026-11-13', 'end_date' => '2026-11-13', 'start_time' => '16:00', 'end_time' => '17:00']);
        $third = $this->overtime(['start_date' => '2026-11-13', 'end_date' => '2026-11-13', 'start_time' => '18:00', 'end_time' => '19:00']);
        $this->overtime(['status' => 'pending_supervisor', 'supervisor_decision' => null, 'start_time' => '20:00', 'end_time' => '21:00']);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/v1/overtime-requests/{$third->id}/reject", ['reason_code' => 'not_needed', 'reason' => 'Tidak diperlukan'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'lembur', 'action' => 'ditolak', 'entity_id' => $third->id]);

        $this->postJson('/api/v1/overtime-requests/approve-bulk', ['ids' => [$first->id, $second->id, $third->id]])
            ->assertOk()
            ->assertJsonPath('data.approved.0', ['id' => $first->id, 'cost' => 75500])
            ->assertJsonPath('data.totals.count', 2)
            ->assertJsonPath('data.totals.minutes', 240)
            ->assertJsonPath('data.failed.0.id', $third->id);

        $this->getJson('/api/v1/overtime-requests/summary?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.by_status.approved', ['count' => 2, 'minutes' => 240, 'estimated_cost' => 75500 + 20600])
            ->assertJsonPath('data.by_status.rejected.estimated_cost', 0)
            ->assertJsonPath('data.by_status.pending_supervisor.count', 1)
            ->assertJsonPath('data.approved_cost_by.sub_unit.0.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.approved_cost_by.sub_unit.0.cost', 96100)
            ->assertJsonPath('data.approved_cost_by.employment_status.0.count', 2);
    }
}
