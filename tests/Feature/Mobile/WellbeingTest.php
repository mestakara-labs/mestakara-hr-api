<?php

namespace Tests\Feature\Mobile;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\WellbeingNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Mood & Curhat di web (Bagian D): rekap, daftar, detail dengan log akses, tindak lanjut 2 hari kerja, anonimisasi.
 */
class WellbeingTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $subUnit;

    private Employee $siti;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-05 10:00:00', 'Asia/Jakarta'));
        $this->subUnit = SubUnit::factory()->create();
        $this->siti = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Siti Rahmawati']);
        $this->workGroupWithSchedule($this->subUnit, [$this->siti], []);
    }

    private function moodEvent(string $date, string $type, ?string $mood): AttendanceEvent
    {
        return AttendanceEvent::query()->create([
            'id' => (string) Str::uuid(), 'employee_id' => $this->siti->id, 'event_type' => $type, 'work_date' => $date,
            'occurred_at' => "{$date} 08:00:00", 'is_valid' => true, 'mood' => $mood,
        ]);
    }

    private function note(array $attributes = []): WellbeingNote
    {
        return WellbeingNote::query()->create([
            'employee_id' => $this->siti->id, 'sub_unit_id' => $this->subUnit->id, 'event_type' => 'clock_in', 'mood' => 'lelah',
            'text' => 'Beban kerja berat minggu ini', 'tags' => ['Ingin diskusi dengan atasan'], 'is_anonymous' => false,
            'received_date' => '2026-11-04', 'received_part_of_day' => 'pagi', 'received_at' => now(), 'status' => 'new',
            ...$attributes,
        ]);
    }

    public function test_only_admin_sdm_can_read_wellbeing(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->subUnit)->create());

        $this->getJson('/api/v1/wellbeing/summary')->assertForbidden();
        $this->getJson('/api/v1/wellbeing/notes')->assertForbidden();
    }

    public function test_summary_counts_moods_notes_and_groups(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->moodEvent('2026-11-03', 'clock_in', 'senang');
        $this->moodEvent('2026-11-03', 'clock_out', 'lelah');
        $this->moodEvent('2026-11-04', 'clock_in', 'senang');
        $this->moodEvent('2026-11-04', 'clock_out', null);
        $this->note();
        $this->note(['employee_id' => null, 'is_anonymous' => true, 'received_at' => null, 'tags' => []]);

        $this->getJson('/api/v1/wellbeing/summary?from=2026-11-01&to=2026-11-05')
            ->assertOk()
            ->assertJsonPath('data.events_total', 4)
            ->assertJsonPath('data.events_with_mood', 3)
            ->assertJsonPath('data.dominant.mood', 'senang')
            ->assertJsonPath('data.dominant.share', 66.7)
            ->assertJsonPath('data.notes', ['total' => 2, 'anonymous' => 1, 'named' => 1, 'new' => 2, 'read' => 0, 'follow_up' => 0, 'done' => 0])
            ->assertJsonPath('data.needs_follow_up.wants_supervisor_talk', 1)
            ->assertJsonPath('data.daily.2.counts.senang', 1)
            ->assertJsonPath('data.daily.2.counts.lelah', 1)
            ->assertJsonPath('data.by_work_group.0.total', 3)
            ->assertJsonPath('data.by_work_group.0.tired_stress_rate', 33.3);
    }

    public function test_design_v2_summary_blocks_and_filters(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $group = $this->workGroupWithSchedule($this->subUnit, [], []);
        $this->moodEvent('2026-11-03', 'clock_in', 'senang');
        $this->moodEvent('2026-11-03', 'clock_out', 'lelah');
        $this->moodEvent('2026-11-04', 'clock_in', 'senang');
        $this->moodEvent('2026-11-04', 'clock_out', null);
        $this->note(['status' => 'needs_follow_up']);
        $this->note(['employee_id' => null, 'is_anonymous' => true, 'received_at' => null, 'tags' => []]);

        $this->getJson('/api/v1/wellbeing/summary?date_from=2026-11-01&date_to=2026-11-05')
            ->assertOk()
            ->assertJsonPath('data.mood_coverage', [
                'rate' => 75, 'with_mood' => 3, 'events' => 4, 'clock_in' => 2, 'clock_out' => 1, 'without_mood' => 1, 'employees' => 1,
            ])
            ->assertJsonPath('data.mood_distribution.top', 'senang')
            ->assertJsonPath('data.mood_distribution.top_rate', 67)
            ->assertJsonPath('data.mood_distribution.counts.lelah', 1)
            ->assertJsonPath('data.notes.follow_up', 1)
            ->assertJsonPath('data.follow_up.open', 1)
            ->assertJsonPath('data.follow_up.by_topic.0', ['label' => 'Ingin diskusi dengan atasan', 'count' => 1])
            ->assertJsonPath('data.by_day.2.clock_in.senang', 1)
            ->assertJsonPath('data.by_day.2.clock_out.lelah', 1)
            ->assertJsonPath('data.by_work_group.0.tired_stressed_rate', 33);

        $this->getJson("/api/v1/wellbeing/summary?date_from=2026-11-01&date_to=2026-11-05&work_group_id={$group->id}")
            ->assertOk()
            ->assertJsonPath('data.mood_coverage.events', 0);

        $items = collect($this->getJson('/api/v1/wellbeing/notes?date_from=2026-11-01&date_to=2026-11-05')->assertOk()->json('data.items'))->keyBy('is_anonymous');
        $this->assertNull($items[1]['employee']);
        $this->assertSame($this->subUnit->name, $items[1]['sub_unit_name']);
        $this->assertSame($this->siti->nik, $items[0]['employee']['nik']);
        $this->assertSame($this->subUnit->id, $items[0]['employee']['sub_unit']['id']);
    }

    public function test_list_is_not_logged_but_detail_is_and_marks_read(): void
    {
        $admin = User::factory()->create(['name' => 'Rina SDM']);
        Sanctum::actingAs($admin);
        $named = $this->note();
        $this->note(['employee_id' => null, 'is_anonymous' => true, 'received_at' => null]);

        $items = collect($this->getJson('/api/v1/wellbeing/notes?from=2026-11-01&to=2026-11-05')->assertOk()->json('data.items'))->keyBy('is_anonymous');
        $this->assertNull($items[1]['employee']);
        $this->assertNull($items[1]['received']['time']);
        $this->assertSame('Siti Rahmawati', $items[0]['employee']['name']);
        $this->assertNotNull($items[0]['employee']['work_group_name']);
        $this->assertDatabaseCount('wellbeing_note_access_logs', 0);

        $this->getJson('/api/v1/wellbeing/notes?from=2026-11-01&to=2026-11-05&anonymous=1')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/wellbeing/notes?from=2026-11-01&to=2026-11-05&anonymous[]=1&anonymous[]=0')->assertJsonPath('data.meta.total', 2);
        $this->getJson('/api/v1/wellbeing/notes?from=2026-11-01&to=2026-11-05&status=new,done&mood[]=lelah&mood[]=senang')->assertJsonPath('data.meta.total', 2);
        $this->getJson('/api/v1/wellbeing/notes?from=2026-11-01&to=2026-11-05&status[]=done')->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/wellbeing/notes?from=2026-11-01&to=2026-11-05&tag[]=Lainnya&tag[]=Ingin%20diskusi%20dengan%20atasan')->assertJsonPath('data.meta.total', 2);

        $this->getJson("/api/v1/wellbeing/notes/{$named->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'read')
            ->assertJsonPath('data.access_logs.0.user_name', 'Rina SDM')
            ->assertJsonPath('data.access_logs.0.action', 'opened');
    }

    public function test_needs_follow_up_sets_due_in_two_working_days_and_logs(): void
    {
        $admin = User::factory()->create();
        Sanctum::actingAs($admin);
        Holiday::query()->create(['date' => '2026-11-09', 'name' => 'Libur Uji', 'type' => 'Libur Nasional']);
        $note = $this->note();

        // Kamis 5 Nov → Jumat 6 (1), Senin 9 libur, Selasa 10 (2).
        $this->patchJson("/api/v1/wellbeing/notes/{$note->id}", [
            'status' => 'needs_follow_up', 'follow_up_owner_id' => $admin->id, 'follow_up_note' => 'Hubungi mandor',
        ])->assertOk()
            ->assertJsonPath('data.status', 'needs_follow_up')
            ->assertJsonPath('data.follow_up_owner.id', $admin->id);

        $this->assertSame('2026-11-10', $note->refresh()->due_at->setTimezone('Asia/Jakarta')->toDateString());
        $this->assertDatabaseHas('wellbeing_note_access_logs', ['wellbeing_note_id' => $note->id, 'action' => 'status_changed']);
        $this->assertDatabaseHas('wellbeing_note_access_logs', ['wellbeing_note_id' => $note->id, 'action' => 'note_changed']);
        $this->assertDatabaseMissing('audit_logs', ['entity_id' => $note->id]);

        $subUnitAdmin = User::factory()->subUnitAdmin($this->subUnit)->create();
        $this->patchJson("/api/v1/wellbeing/notes/{$note->id}", ['status' => 'done', 'follow_up_owner_id' => $subUnitAdmin->id])
            ->assertStatus(422);
    }

    public function test_notes_older_than_one_year_are_anonymized(): void
    {
        $old = $this->note(['received_date' => '2025-10-01']);
        $recent = $this->note();

        $this->artisan('hr:anonymize-wellbeing-notes')->assertSuccessful();

        $old->refresh();
        $this->assertNull($old->employee_id);
        $this->assertNull($old->received_at);
        $this->assertNotNull($old->anonymized_at);
        $this->assertSame('Beban kerja berat minggu ini', $old->text);
        $this->assertSame($this->siti->id, $recent->refresh()->employee_id);
    }
}
