<?php

namespace Tests\Feature\Mobile;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Master Lokasi Absen & lokasi per regu (Bagian B).
 */
class AttendanceLocationTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $subUnit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subUnit = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
    }

    private function form(array $override = []): array
    {
        return [
            'name' => 'Blok Teh 12', 'sub_unit_id' => $this->subUnit->id, 'latitude' => -6.771, 'longitude' => 107.6105,
            'radius_m' => 80, 'is_active' => true, 'notes' => null, ...$override,
        ];
    }

    public function test_admin_sdm_creates_location_with_work_groups_and_it_is_audited(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $group = $this->workGroupWithSchedule($this->subUnit, [], []);

        $id = $this->postJson('/api/v1/attendance-locations', $this->form(['work_group_ids' => [$group->id]]))
            ->assertCreated()
            ->assertJsonPath('data.radius_m', 80)
            ->assertJsonPath('data.work_groups.0.name', $group->name)
            ->assertJsonPath('data.work_groups_count', 1)
            ->json('data.id');

        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'lokasi-absen', 'action' => 'dibuat', 'entity_id' => $id]);

        $this->getJson("/api/v1/work-groups/{$group->id}")
            ->assertOk()
            ->assertJsonPath('data.locations.0.id', $id)
            ->assertJsonPath('data.locations.0.is_active', true);

        $this->getJson('/api/v1/attendance-locations?per_page=all')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/attendance-locations/summary')
            ->assertOk()
            ->assertJsonPath('data.active', 1)
            ->assertJsonPath('data.work_groups_with_location', 1);
    }

    public function test_radius_is_validated(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/attendance-locations', $this->form(['radius_m' => 5]))
            ->assertStatus(422)
            ->assertJsonPath('errors.radius_m.0', 'Radius harus 10–2000 meter');
    }

    public function test_used_location_cannot_be_deleted(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $used = $this->location();
        $employee = $this->employeeWithAssignment($this->subUnit);
        AttendanceEvent::query()->create([
            'employee_id' => $employee->id, 'event_type' => 'clock_in', 'work_date' => '2026-11-03', 'occurred_at' => '2026-11-03 07:50:00',
            'is_valid' => true, 'attendance_location_id' => $used->id,
        ]);
        $unused = $this->location(['name' => 'Blok B']);

        $this->deleteJson("/api/v1/attendance-locations/{$used->id}")->assertStatus(422);
        $this->deleteJson("/api/v1/attendance-locations/{$unused->id}")->assertOk();
        $this->assertNull(AttendanceLocation::query()->find($unused->id));
    }

    public function test_sub_unit_admin_picks_only_active_locations_for_own_work_group(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->subUnit)->create());
        $group = $this->workGroupWithSchedule($this->subUnit, [], []);
        $active = $this->location();
        $inactive = $this->location(['name' => 'Blok Lama', 'is_active' => false]);
        $form = [
            'name' => $group->name, 'sub_unit_id' => $this->subUnit->id, 'work_pattern_id' => $group->work_pattern_id,
            'rotation_mode' => 'Tetap', 'anchor_date' => '2020-01-01', 'members' => [],
        ];

        $this->postJson('/api/v1/attendance-locations', $this->form())->assertForbidden();
        $this->getJson('/api/v1/attendance-locations')->assertOk();

        $this->putJson("/api/v1/work-groups/{$group->id}", [...$form, 'location_ids' => [$inactive->id]])
            ->assertStatus(422)
            ->assertJsonPath('errors.location_ids.0', 'Lokasi "Blok Lama" nonaktif dan tidak dapat dipilih');

        $this->putJson("/api/v1/work-groups/{$group->id}", [...$form, 'location_ids' => [$active->id]])
            ->assertOk()
            ->assertJsonPath('data.locations.0.name', 'Kebun Blok A');

        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'regu', 'entity_id' => $group->id, 'action' => 'diubah']);
    }

    public function test_work_group_mobile_stats(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $siti = $this->employeeWithAssignment($this->subUnit);
        $this->mobileAccount($siti);
        $group = $this->workGroupWithSchedule($this->subUnit, [$siti], []);
        foreach ([true, false] as $index => $valid) {
            AttendanceEvent::query()->create([
                'employee_id' => $siti->id, 'event_type' => $index === 0 ? 'clock_in' : 'clock_out', 'work_date' => '2026-11-03',
                'occurred_at' => '2026-11-03 08:00:00', 'is_valid' => $valid,
            ]);
        }

        $this->getJson("/api/v1/work-groups/{$group->id}/mobile-stats?month=2026-11")
            ->assertOk()
            ->assertJsonPath('data.events_count', 2)
            ->assertJsonPath('data.outside_area_count', 1)
            ->assertJsonPath('data.outside_area_rate', 50)
            ->assertJsonPath('data.casual_members', 1)
            ->assertJsonPath('data.members_with_account', 1);
    }
}
