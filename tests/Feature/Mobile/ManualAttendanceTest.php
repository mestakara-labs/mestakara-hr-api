<?php

namespace Tests\Feature\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\WorkGroup;
use App\Services\Mobile\DailyRecap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Absen manual oleh atasan / admin web (desain v2 Bagian E3).
 */
class ManualAttendanceTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private Employee $siti;

    private Employee $dedi;

    private WorkGroup $group;

    private AttendanceLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-11-05 10:00:00');
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->siti = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Siti']);
        $this->dedi = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Dedi']);
        $this->location = $this->location();
        $this->group = $this->workGroupWithSchedule($this->kertamanah, [$this->siti, $this->dedi], ['2026-11-03', '2026-11-04'], [$this->location]);
    }

    private function form(array $override = []): array
    {
        return [
            'mode' => 'employee', 'employee_id' => $this->siti->id, 'date' => '2026-11-03', 'clock_type' => 'in_out',
            'clock_in' => '07:55', 'clock_out' => '16:10', 'location_mode' => 'work_location', 'location_id' => $this->location->id,
            'reason' => 'HP rusak atau hilang', ...$override,
        ];
    }

    public function test_context_shows_shift_locations_and_block_reason(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/v1/manual-attendances/context?employee_id={$this->siti->id}&date=2026-11-03")
            ->assertOk()
            ->assertJsonPath('data.employee.name', 'Siti')
            ->assertJsonPath('data.shift.start', '08:00')
            ->assertJsonPath('data.work_group_locations.0.id', $this->location->id)
            ->assertJsonPath('data.existing', null)
            ->assertJsonPath('data.blocked_reason', null);

        AttendanceDay::query()->create([
            'employee_id' => $this->dedi->id, 'date' => '2026-11-03', 'status_code' => AttendanceCode::Sick->value,
            'source' => AttendanceSource::ImportExcel->value,
        ]);
        $this->getJson("/api/v1/manual-attendances/group-preview?work_group_id={$this->group->id}&date=2026-11-03")
            ->assertOk()
            ->assertJsonPath('data.locations.0.id', $this->location->id)
            ->assertJsonPath('data.members.0.employee.name', 'Dedi')
            ->assertJsonPath('data.members.0.current_status', 'sick')
            ->assertJsonPath('data.members.0.selectable', false)
            ->assertJsonPath('data.members.0.skip_reason', 'on_leave')
            ->assertJsonPath('data.members.1.current_status', 'not_clocked');
    }

    public function test_per_employee_fills_attendance_day_keeps_app_clock_in_and_is_audited(): void
    {
        Sanctum::actingAs(User::factory()->create(['name' => 'Rina']));
        AttendanceDay::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-03', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-03 07:50:00', 'late_minutes' => 0, 'source' => AttendanceSource::Mobile->value,
        ]);

        $id = $this->post('/api/v1/manual-attendances', [
            ...$this->form(['clock_in' => '09:00']),
            'attachment' => UploadedFile::fake()->create('surat.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.skipped', [])
            ->json('data.created.0.id');

        $day = AttendanceDay::query()->where('employee_id', $this->siti->id)->firstOrFail();
        $this->assertSame(AttendanceSource::Manual, $day->source);
        $this->assertSame('07:50', $day->clock_in_at->format('H:i'));
        $this->assertSame('16:10', $day->clock_out_at->format('H:i'));
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'absen-manual', 'action' => 'dibuat', 'entity_id' => $id]);

        $this->getJson("/api/v1/manual-attendances/{$id}")
            ->assertOk()
            ->assertJsonPath('data.reason', 'HP rusak atau hilang')
            ->assertJsonPath('data.location_name', 'Kebun Blok A')
            ->assertJsonPath('data.attachment.name', 'surat.pdf')
            ->assertJsonPath('data.created_by.name', 'Rina');

        $this->getJson('/api/v1/attendance-records?date_from=2026-11-03&date_to=2026-11-03&flags[]=manual')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.recorded_by.type', 'admin')
            ->assertJsonPath('data.items.0.manual_attendance_id', $id);

        // Hari yang sudah lengkap dilewati.
        $this->postJson('/api/v1/manual-attendances', $this->form())
            ->assertOk()
            ->assertJsonPath('data.skipped.0.reason', 'already_complete');
    }

    public function test_per_work_group_and_cancel_recomputes_from_app_events(): void
    {
        Sanctum::actingAs(User::factory()->create());
        AttendanceEvent::query()->create([
            'employee_id' => $this->dedi->id, 'event_type' => 'clock_in', 'work_date' => '2026-11-04', 'occurred_at' => '2026-11-04 07:58:00',
            'status' => 'accepted', 'is_valid' => true, 'attendance_mode' => 'regular',
        ]);
        app(DailyRecap::class)->recompute($this->dedi->id, '2026-11-04');

        $response = $this->postJson('/api/v1/manual-attendances', [
            'mode' => 'work_group', 'work_group_id' => $this->group->id, 'date' => '2026-11-04', 'location_id' => $this->location->id,
            'reason' => 'Gangguan sinyal di blok',
            'entries' => [
                ['employee_id' => $this->siti->id, 'clock_in' => '08:00', 'clock_out' => '16:00'],
                ['employee_id' => $this->dedi->id, 'clock_in' => null, 'clock_out' => '16:05'],
            ],
        ])->assertCreated()->assertJsonCount(2, 'data.created');

        $dediManual = collect($response->json('data.created'))->firstWhere('employee_id', $this->dedi->id)['id'];
        $this->assertSame('16:05', AttendanceDay::query()->where('employee_id', $this->dedi->id)->firstOrFail()->clock_out_at->format('H:i'));

        $this->postJson("/api/v1/manual-attendances/{$dediManual}/cancel", [])->assertStatus(422);
        $this->postJson("/api/v1/manual-attendances/{$dediManual}/cancel", ['reason' => 'Salah input jam'])
            ->assertOk()
            ->assertJsonPath('data.cancel_reason', 'Salah input jam');

        $day = AttendanceDay::query()->where('employee_id', $this->dedi->id)->firstOrFail();
        $this->assertSame(AttendanceSource::Mobile, $day->source);
        $this->assertNull($day->clock_out_at);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'absen-manual', 'action' => 'dibatalkan', 'entity_id' => $dediManual]);
    }

    public function test_rejects_future_date_locked_period_and_other_sub_unit(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/manual-attendances', $this->form(['date' => '2026-11-06']))
            ->assertStatus(422)
            ->assertJsonPath('errors.date.0', 'Tanggal tidak boleh di masa depan');
        $this->postJson('/api/v1/manual-attendances', $this->form(['reason' => 'HP']))->assertStatus(422);

        PayrollPeriod::query()->create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked, 'locked_at' => now()]);
        $this->postJson('/api/v1/manual-attendances', $this->form(['date' => '2026-10-30']))
            ->assertStatus(422)
            ->assertJsonPath('errors.date.0', 'Periode upah tanggal ini sudah dikunci');

        $malabar = SubUnit::factory()->create();
        Sanctum::actingAs(User::factory()->subUnitAdmin($malabar)->create());
        $this->postJson('/api/v1/manual-attendances', $this->form())->assertStatus(422);
        $this->getJson("/api/v1/manual-attendances/context?employee_id={$this->siti->id}&date=2026-11-03")->assertForbidden();
    }
}
