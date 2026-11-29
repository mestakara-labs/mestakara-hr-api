<?php

namespace Tests\Feature\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\Employee;
use App\Models\Schedule;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rekap Daftar Hadir (desain v2 Bagian E1): semua absen, satu baris per karyawan per tanggal.
 */
class AttendanceRecordTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private SubUnit $malabar;

    private Employee $siti;

    private Employee $budi;

    private const RANGE = 'date_from=2026-11-02&date_to=2026-11-04';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-05 10:00:00');
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->malabar = SubUnit::factory()->create(['name' => 'Kebun Malabar']);
        $this->siti = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Siti']);
        $this->budi = $this->employeeWithAssignment($this->malabar, attributes: ['name' => 'Budi']);
        $location = $this->location();
        $this->workGroupWithSchedule($this->kertamanah, [$this->siti], ['2026-11-02', '2026-11-03', '2026-11-04'], [$location]);
        $this->workGroupWithSchedule($this->malabar, [$this->budi], ['2026-11-02']);

        // Siti 02: tepat waktu dari aplikasi, di luar area (bertanda). 03: terlambat 18 menit, tanpa absen pulang. 04: tidak hadir.
        $schedule = fn (string $date) => Schedule::query()->where('employee_id', $this->siti->id)->whereDate('work_date', $date)->value('id');
        $event = AttendanceEvent::query()->create([
            'employee_id' => $this->siti->id, 'event_type' => 'clock_in', 'work_date' => '2026-11-02', 'occurred_at' => '2026-11-02 07:52:00',
            'received_at' => '2026-11-02 00:52:00', 'status' => 'accepted', 'is_valid' => false, 'attendance_mode' => 'regular',
            'attendance_location_id' => $location->id, 'distance_m' => 312, 'accuracy_m' => 18, 'latitude' => -6.77, 'longitude' => 107.61,
        ]);
        AttendanceEventReview::query()->create(['attendance_event_id' => $event->id, 'flags' => ['outside_area'], 'status' => 'pending']);
        AttendanceDay::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-02', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-02 07:52:00', 'clock_out_at' => '2026-11-02 16:05:00', 'late_minutes' => 0, 'early_leave_minutes' => 0,
            'schedule_id' => $schedule('2026-11-02'), 'source' => AttendanceSource::Mobile->value,
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $this->siti->id, 'date' => '2026-11-03', 'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => '2026-11-03 08:18:00', 'late_minutes' => 18, 'schedule_id' => $schedule('2026-11-03'),
            'source' => AttendanceSource::Mobile->value,
        ]);
        AttendanceDay::query()->create([
            'employee_id' => $this->budi->id, 'date' => '2026-11-02', 'status_code' => AttendanceCode::Sick->value,
            'source' => AttendanceSource::ImportExcel->value,
        ]);
    }

    public function test_list_has_one_row_per_employee_per_date_including_absent_days(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&sort=date')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 4);
        $rows = collect($response->json('data.items'))->keyBy(fn (array $row) => $row['employee']['name'].' '.$row['date']);

        $first = $rows['Siti 2026-11-02'];
        $this->assertSame('07:52', $first['clock_in']['time']);
        $this->assertSame('on_time', $first['clock_in']['note']['code']);
        $this->assertSame(312, $first['clock_in']['distance_m']);
        $this->assertFalse($first['clock_in']['inside_area']);
        $this->assertSame(['outside_area'], $first['flags']);
        $this->assertSame('pending', $first['review']['status']);
        $this->assertSame('pending', $first['review']['events'][0]['status']);
        $this->assertSame($first['clock_in']['event_id'], $first['review']['events'][0]['id']);
        $this->assertSame('self', $first['recorded_by']['type']);
        $this->assertSame('Kebun Kertamanah', $first['employee']['sub_unit']['name']);
        $this->assertSame('08:00', $first['shift']['start']);

        $this->assertSame(['code' => 'late', 'minutes' => 18, 'label' => 'Terlambat'], $rows['Siti 2026-11-03']['clock_in']['note']);
        $this->assertSame('no_clock_out', $rows['Siti 2026-11-03']['clock_out']['note']['code']);
        $this->assertSame('absent', $rows['Siti 2026-11-04']['clock_in']['note']['code']);
        $this->assertNull($rows['Siti 2026-11-04']['attendance_code']);
        $this->assertSame('S', $rows['Budi 2026-11-02']['attendance_code']);

        $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&clock_in_note[]=late')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.date', '2026-11-03');
        $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&flags[]=outside_area')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&clock_in_note=absent')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/attendance-records?'.self::RANGE."&sub_unit_id={$this->malabar->id}")->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&search=budi')->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/attendance-records?'.self::RANGE."&sub_unit_ids[]={$this->malabar->id}")->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&work_group_name[]=Regu%20Tidak%20Ada')->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/attendance-records?'.self::RANGE.'&sort=-clockInDistance')->assertOk()->assertJsonPath('data.items.0.clock_in.distance_m', 312);
    }

    public function test_summary_cards_and_ranking(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/attendance-records/summary?'.self::RANGE)
            ->assertOk()
            ->assertJsonPath('data.attendance.present_days', 2)
            ->assertJsonPath('data.attendance.scheduled_days', 4)
            ->assertJsonPath('data.attendance.rate', 50)
            ->assertJsonPath('data.attendance.from_app', 2)
            ->assertJsonPath('data.punctuality.on_time', 1)
            ->assertJsonPath('data.punctuality.late', 1)
            ->assertJsonPath('data.punctuality.avg_late_minutes', 18)
            ->assertJsonPath('data.punctuality.no_clock_out', 1)
            ->assertJsonPath('data.absence.days', 2)
            ->assertJsonPath('data.absence.sick', 1)
            ->assertJsonPath('data.absence.without_notice', 1)
            ->assertJsonPath('data.needs_review.unreviewed', 1)
            ->assertJsonPath('data.needs_review.outside_area', 1)
            ->assertJsonPath('data.by_sub_unit.0.name', 'Kebun Malabar')
            ->assertJsonPath('data.by_sub_unit.0.attendance_rate', 0)
            ->assertJsonPath('data.unit_total.employees', 2)
            ->assertJsonPath('data.ranking.most_diligent.0.employee.name', 'Siti')
            ->assertJsonPath('data.ranking.needs_attention.0.employee.name', 'Budi')
            ->assertJsonPath('data.ranking.needs_attention.0.absence_note', '1 sakit')
            ->assertJsonPath('data.ranking.most_late.0.late_count', 1);
    }

    public function test_sub_unit_admin_sees_only_managed_employees_and_export_works(): void
    {
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($this->kertamanah)->create(), $this->siti));

        $this->getJson('/api/v1/attendance-records?'.self::RANGE)->assertOk()->assertJsonPath('data.meta.total', 3);
        // Filter sub unit lain hanya menyaring (Budi di Malabar tidak dikelola).
        $this->getJson('/api/v1/attendance-records?'.self::RANGE."&sub_unit_id={$this->malabar->id}")->assertOk()->assertJsonPath('data.meta.total', 0);
        $this->getJson('/api/v1/attendance-records?date_from=2026-11-04&date_to=2026-11-02')->assertStatus(422);

        $response = $this->get('/api/v1/attendance-records/export?'.self::RANGE)->assertOk();
        $this->assertStringContainsString('Rekap Daftar Hadir 2026-11-02 sd 2026-11-04.xlsx', (string) $response->headers->get('Content-Disposition'));
    }
}
