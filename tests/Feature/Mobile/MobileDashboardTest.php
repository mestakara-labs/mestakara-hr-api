<?php

namespace Tests\Feature\Mobile;

use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Blok aplikasi mobile di dashboard (Bagian E): cakupan sub unit, mood & verifikasi hanya untuk ability-nya.
 */
class MobileDashboardTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    public function test_mobile_block_follows_scope_and_abilities(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 09:00:00', 'Asia/Jakarta'));
        $own = SubUnit::factory()->create();
        $other = SubUnit::factory()->create();
        $siti = $this->employeeWithAssignment($own);
        $this->mobileAccount($siti);
        $rina = $this->employeeWithAssignment($own);
        $budi = $this->employeeWithAssignment($other);
        $event = fn ($employee, ?string $recordedBy, ?string $mood) => AttendanceEvent::query()->create([
            'id' => (string) Str::uuid(), 'employee_id' => $employee->id, 'event_type' => 'clock_in', 'work_date' => '2026-11-03',
            'occurred_at' => '2026-11-03 08:00:00', 'is_valid' => true, 'recorded_by' => $recordedBy, 'mood' => $mood,
        ]);
        $flagged = $event($siti, null, 'senang');
        AttendanceEventReview::query()->create(['attendance_event_id' => $flagged->id, 'flags' => ['offline'], 'status' => 'pending']);
        $event($budi, User::factory()->create()->id, null);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.mobile.events_this_month', 2)
            ->assertJsonPath('data.mobile.self_clock_rate', 50)
            ->assertJsonPath('data.mobile.casual_employees', 3)
            ->assertJsonPath('data.mobile.casual_without_account', 2)
            ->assertJsonPath('data.mobile.flagged_unreviewed', 1)
            ->assertJsonPath('data.mobile.pending_verifications', 0)
            ->assertJsonPath('data.mobile.mood_distribution.senang', 1);

        $this->getJson('/api/v1/dashboard/mobile-summary')
            ->assertOk()
            ->assertJsonPath('data.events_this_month', 2)
            ->assertJsonPath('data.mood_distribution.senang', 1);

        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($own)->create(), $siti, $rina));
        $this->getJson('/api/v1/dashboard/mobile-summary')
            ->assertOk()
            ->assertJsonPath('data.events_this_month', 1)
            ->assertJsonPath('data.mood_distribution', null);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.mobile.events_this_month', 1)
            ->assertJsonPath('data.mobile.casual_employees', 2)
            ->assertJsonPath('data.mobile.casual_without_account', 1)
            ->assertJsonPath('data.mobile.pending_verifications', null)
            ->assertJsonPath('data.mobile.mood_distribution', null);
    }
}
