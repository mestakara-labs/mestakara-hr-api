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

    public function test_location_detail_list_stats_and_review_reasons(): void
    {
        $this->travelTo('2026-11-20 10:00:00');
        $admin = User::factory()->create(['name' => 'Rina']);
        Sanctum::actingAs($admin);
        $employee = $this->employeeWithAssignment($this->subUnit);
        $group = $this->workGroupWithSchedule($this->subUnit, [$employee], []);
        $busy = $this->location(['sub_unit_id' => $this->subUnit->id]);
        $group->locations()->attach($busy->id);
        $idle = $this->location(['name' => 'Blok Sepi']);
        AttendanceLocation::query()->update(['created_at' => '2026-09-01 08:00:00']);
        foreach ([[true, 10], [true, 20], [false, 120]] as $index => [$valid, $accuracy]) {
            AttendanceEvent::query()->create([
                'employee_id' => $employee->id, 'event_type' => 'clock_in', 'work_date' => "2026-11-1{$index}",
                'occurred_at' => "2026-11-1{$index} 07:5{$index}:00", 'is_valid' => $valid, 'attendance_location_id' => $busy->id,
                'latitude' => -6.771, 'longitude' => 107.6105, 'accuracy_m' => $accuracy, 'distance_m' => 30,
                'status' => 'accepted', 'attendance_mode' => 'regular',
            ]);
        }

        $this->getJson("/api/v1/attendance-locations/{$busy->id}")
            ->assertOk()
            ->assertJsonPath('data.events_this_month', 3)
            ->assertJsonPath('data.outside_area_this_month.count', 1)
            ->assertJsonPath('data.outside_area_this_month.rate', 33.3)
            ->assertJsonPath('data.needs_review', true)
            ->assertJsonPath('data.review_reasons', ['outside_over_threshold'])
            ->assertJsonPath('data.last_used_at', '2026-11-12T07:52:00+07:00')
            ->assertJsonCount(3, 'data.recent_events')
            ->assertJsonPath('data.recent_events.0.inside', false);

        $this->getJson("/api/v1/attendance-locations/{$idle->id}")
            ->assertOk()
            ->assertJsonPath('data.review_reasons', ['unused_30_days', 'without_group']);

        $this->putJson("/api/v1/attendance-locations/{$idle->id}", $this->form(['name' => 'Blok Sepi', 'is_active' => false]))
            ->assertOk()
            ->assertJsonPath('data.updated_by', 'Rina')
            ->assertJsonPath('data.needs_review', false);

        $this->getJson('/api/v1/attendance-locations/summary')
            ->assertOk()
            ->assertJsonPath('data.active', 1)
            ->assertJsonPath('data.by_sub_unit.0.active', 1)
            ->assertJsonPath('data.work_groups.without_location', 0)
            ->assertJsonPath('data.work_groups.employees_covered', 1)
            ->assertJsonPath('data.area.inside', 2)
            ->assertJsonPath('data.area.outside', 1)
            ->assertJsonPath('data.area.avg_accuracy_m', 50)
            ->assertJsonPath('data.needs_review.total', 1)
            ->assertJsonPath('data.needs_review.outside_over_threshold', 1)
            ->assertJsonPath('data.review_thresholds.unused_days', 30);
    }

    public function test_sub_unit_admin_cannot_open_location_detail(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->subUnit)->create());

        $this->getJson("/api/v1/attendance-locations/{$this->location()->id}")->assertForbidden();
    }
}
