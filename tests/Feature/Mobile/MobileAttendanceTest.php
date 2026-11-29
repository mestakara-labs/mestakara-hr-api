<?php

namespace Tests\Feature\Mobile;

use App\Enums\AttendanceSource;
use App\Enums\EmploymentStatus;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\WellbeingNote;
use App\Services\Attendance\AttendanceDayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Absen mobile: absen sendiri, absen oleh atasan, tanda, rekap harian, riwayat, dan Absen Bertanda di web (Bagian C).
 * Jadwal uji: Shift Pagi 08:00–16:00 (toleransi 10 mnt, masuk dibuka 06:00, pulang ditutup 20:00) pada 2–4 Nov 2026.
 */
class MobileAttendanceTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $subUnit;

    private Employee $siti;

    private User $sitiAccount;

    private AttendanceLocation $blockA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subUnit = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->siti = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Siti Rahmawati']);
        $this->sitiAccount = $this->mobileAccount($this->siti);
        $this->blockA = $this->location();
        $this->workGroupWithSchedule($this->subUnit, [$this->siti], ['2026-11-02', '2026-11-03', '2026-11-04'], [$this->blockA]);
        $this->at('2026-11-03 07:52:00');
    }

    /** Waktu server = jam dinding WIB itu. */
    private function at(string $wallClock): void
    {
        Carbon::setTestNow(Carbon::parse($wallClock, 'Asia/Jakarta'));
    }

    private function event(array $override = []): array
    {
        return [
            'id' => (string) Str::uuid(),
            'event_type' => 'clock_in',
            'device_time' => '2026-11-03T07:52:00+07:00',
            'latitude' => -6.7710, 'longitude' => 107.6106, 'accuracy_m' => 8,
            'device_id' => 'hp-1',
            'is_offline' => false,
            'integrity' => ['rooted' => false, 'emulator' => false, 'mocked_location' => false, 'developer_mode' => false],
            'mood' => 'senang',
            'note' => null,
            'attendance_mode' => 'regular',
            'field_duty' => null,
            ...$override,
        ];
    }

    private function send(array $events, ?User $user = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->withHeaders($this->mobileHeaders($user ?? $this->sitiAccount))
            ->postJson('/api/v1/mobile/attendance-events', ['events' => $events]);
    }

    public function test_online_clock_in_inside_area_is_accepted_and_fills_the_day(): void
    {
        $event = $this->event();

        $this->send([$event])
            ->assertOk()
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.0.is_valid', true)
            ->assertJsonPath('data.0.work_location_name', 'Kebun Blok A')
            ->assertJsonPath('data.0.attendance_label', 'Tepat waktu')
            ->assertJsonPath('data.0.occurred_at', '2026-11-03T07:52:00+07:00')
            ->assertJsonPath('data.0.flags', []);

        $day = AttendanceDay::query()->where('employee_id', $this->siti->id)->firstOrFail();
        $this->assertSame('K', $day->status_code->value);
        $this->assertSame(AttendanceSource::Mobile, $day->source);
        $this->assertSame('07:52', $day->clock_in_at->format('H:i'));
        $this->assertSame(0, $day->late_minutes);
        $this->assertSame(0, AttendanceEventReview::query()->count());

        // Kiriman ulang dengan id yang sama: jawaban sama, tanpa data baru.
        $this->send([$event])->assertOk()->assertJsonPath('data.0.status', 'accepted');
        $this->assertSame(1, AttendanceEvent::query()->count());

        // Id lain, hari & jenis sama: anti-ganda.
        $this->send([$this->event()])
            ->assertOk()
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.code', 'already_recorded')
            ->assertJsonPath('data.0.message', 'Sudah absen masuk pukul 07.52');
    }

    public function test_outside_area_uses_loose_rule_and_is_flagged(): void
    {
        // ±89 m dari titik, akurasi 30 m → efektif ±59 m > radius 50 m.
        $this->send([$this->event(['latitude' => -6.7702, 'accuracy_m' => 30])])
            ->assertOk()
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.0.is_valid', false)
            ->assertJsonPath('data.0.invalid_reason', 'di luar area')
            ->assertJsonPath('data.0.flags', ['outside_area']);

        // Akurasi 45 m → efektif ±44 m ≤ radius: valid.
        $this->at('2026-11-03 16:05:00');
        $this->send([$this->event(['event_type' => 'clock_out', 'device_time' => '2026-11-03T16:05:00+07:00', 'latitude' => -6.7702, 'accuracy_m' => 45])])
            ->assertJsonPath('data.0.is_valid', true)
            ->assertJsonPath('data.0.attendance_label', 'Sesuai jadwal');

        $this->assertSame(493, AttendanceDay::query()->value('worked_minutes'));
    }

    public function test_offline_event_uses_device_time_and_late_minutes(): void
    {
        $this->at('2026-11-03 11:00:00');

        $this->send([$this->event(['is_offline' => true, 'device_time' => '2026-11-03T08:14:00+07:00'])])
            ->assertJsonPath('data.0.occurred_at', '2026-11-03T08:14:00+07:00')
            ->assertJsonPath('data.0.attendance_label', 'Terlambat 14 mnt')
            ->assertJsonPath('data.0.flags', ['offline']);

        $event = AttendanceEvent::query()->firstOrFail();
        $this->assertSame('device', $event->time_source);
        $this->assertSame(14, AttendanceDay::query()->value('late_minutes'));
    }

    public function test_offline_time_without_offset_is_wib_and_future_time_is_rejected(): void
    {
        $this->at('2026-11-03 09:00:00');

        // Tanpa offset = jam dinding WIB (bukan UTC).
        $this->send([$this->event(['is_offline' => true, 'device_time' => '2026-11-03T08:05:00.123'])])
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.0.occurred_at', '2026-11-03T08:05:00+07:00');

        // Lebih dari 5 menit di depan waktu server: ditolak, tidak disimpan.
        $this->send([$this->event(['event_type' => 'clock_out', 'is_offline' => true, 'device_time' => '2026-11-03T16:05:00+07:00'])])
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.code', 'invalid');
        $this->assertSame(1, AttendanceEvent::query()->count());
    }

    public function test_rooted_device_and_outside_window_and_no_schedule_are_rejected(): void
    {
        $this->send([$this->event(['integrity' => ['rooted' => true]])])
            ->assertJsonPath('data.0.code', 'integrity_failed')
            ->assertJsonPath('data.0.message', 'HP Anda terdeteksi di-root, tidak dapat melakukan absen.');

        $this->at('2026-11-03 05:00:00');
        $this->send([$this->event()])->assertJsonPath('data.0.code', 'outside_window');

        $this->at('2026-11-07 07:50:00');
        $this->send([$this->event()])->assertJsonPath('data.0.code', 'no_schedule');

        $this->assertSame(0, AttendanceEvent::query()->count());
    }

    public function test_locked_period_rejects_but_keeps_flagged_record(): void
    {
        PayrollPeriod::query()->create(['period' => '2026-11', 'status' => PayrollPeriodStatus::Locked]);

        $event = $this->event(['is_offline' => true]);
        $this->send([$event])
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.code', 'period_locked');

        $stored = AttendanceEvent::query()->with('review')->findOrFail($event['id']);
        $this->assertSame('rejected', $stored->status);
        $this->assertSame('needs_correction', $stored->review->status->value);
        $this->assertSame(['rejected_period_locked', 'offline'], $stored->review->flags);
        $this->assertSame(0, AttendanceDay::query()->count());

        // Kiriman ulang: tetap ditolak dengan kode yang sama.
        $this->send([$event])->assertJsonPath('data.0.code', 'period_locked');
    }

    public function test_mood_and_named_or_anonymous_note(): void
    {
        $named = $this->event(['note' => ['text' => 'Hari yang produktif', 'tags' => ['Kerja tim solid'], 'is_anonymous' => false]]);
        $this->send([$named])->assertJsonPath('data.0.status', 'accepted');
        $this->send([$named]);

        $this->at('2026-11-03 16:30:00');
        $this->send([$this->event([
            'event_type' => 'clock_out', 'mood' => 'lelah',
            'note' => ['text' => 'Beban kerja berat', 'tags' => ['Ingin diskusi dengan atasan'], 'is_anonymous' => true],
        ])]);

        $this->assertSame(2, WellbeingNote::query()->count());
        $notes = WellbeingNote::query()->get()->keyBy(fn (WellbeingNote $note) => $note->is_anonymous ? 'anon' : 'named');
        $this->assertSame($this->siti->id, $notes['named']->employee_id);
        $this->assertSame($named['id'], $notes['named']->attendance_event_id);
        $this->assertNull($notes['anon']->employee_id);
        $this->assertNull($notes['anon']->attendance_event_id);
        $this->assertNull($notes['anon']->received_at);
        $this->assertSame('sore', $notes['anon']->received_part_of_day);
        $this->assertSame($this->subUnit->id, $notes['anon']->sub_unit_id);
        $this->assertSame('lelah', AttendanceEvent::query()->where('event_type', 'clock_out')->value('mood'));
    }

    public function test_supervisor_clocks_in_subordinates_with_anti_double(): void
    {
        $dewi = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value, ['name' => 'Dewi Lestari']);
        $wawan = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value, ['name' => 'Wawan Hermawan']);
        $stranger = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Orang Lain']);
        $this->linkSupervisor($this->siti, $dewi);
        $this->linkSupervisor($this->siti, $wawan);
        $dewiAccount = $this->mobileAccount($dewi);
        $wawanAccount = $this->mobileAccount($wawan);

        $proxy = fn (Employee $employee) => [...$this->event(['mood' => null]), 'employee_id' => $employee->id];

        Auth::forgetGuards();
        $this->withHeaders($this->mobileHeaders($dewiAccount))
            ->postJson('/api/v1/mobile/subordinate-attendance-events', ['events' => [$proxy($this->siti), $proxy($stranger)]])
            ->assertOk()
            ->assertJsonPath('data.0.employee_id', $this->siti->id)
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.1.status', 'rejected')
            ->assertJsonPath('data.1.code', 'not_subordinate');

        Auth::forgetGuards();
        $this->withHeaders($this->mobileHeaders($wawanAccount))
            ->postJson('/api/v1/mobile/subordinate-attendance-events', ['events' => [$proxy($this->siti)]])
            ->assertJsonPath('data.0.code', 'already_recorded')
            ->assertJsonPath('data.0.message', 'Sudah diabsenkan oleh Dewi L. pukul 07.52');

        $event = AttendanceEvent::query()->with('review')->where('recorded_by', $dewiAccount->id)->firstOrFail();
        $this->assertNull($event->attendance_location_id);
        $this->assertNull($event->mood);
        $this->assertSame(['by_supervisor'], $event->review->flags);
        $this->assertSame(AttendanceSource::Supervisor, AttendanceDay::query()->value('source'));

        Auth::forgetGuards();
        $this->withHeaders($this->mobileHeaders($dewiAccount))
            ->getJson('/api/v1/mobile/subordinate-attendance-events?date=2026-11-03')
            ->assertOk()
            ->assertJsonPath('data.0.employee_name', 'Siti Rahmawati');
    }

    public function test_proxy_endpoint_uses_proxy_route(): void
    {
        $dewi = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value, ['name' => 'Dewi Lestari']);
        $this->linkSupervisor($this->siti, $dewi);
        $dewiAccount = $this->mobileAccount($dewi);

        Auth::forgetGuards();
        $headers = $this->mobileHeaders($dewiAccount);
        $this->withHeaders($headers)
            ->postJson('/api/v1/mobile/subordinate-attendance-events', ['events' => [[...$this->event(), 'employee_id' => $this->siti->id]]])
            ->assertOk()
            ->assertJsonPath('data.0.status', 'accepted');

        $this->withHeaders($headers)
            ->getJson('/api/v1/mobile/subordinates?filter=not_clocked_out')
            ->assertOk()
            ->assertJsonPath('meta.counts.all', 1)
            ->assertJsonPath('meta.counts.not_clocked_out', 1)
            ->assertJsonPath('data.0.clock_in.by_name', 'Dewi L.');

        // Bukan atasan: 403.
        Auth::forgetGuards();
        $this->withHeaders($this->mobileHeaders($this->sitiAccount))
            ->getJson('/api/v1/mobile/subordinates')
            ->assertForbidden()
            ->assertJsonPath('code', 'not_supervisor');
    }

    public function test_today_history_schedules_and_work_locations(): void
    {
        $this->send([$this->event()]);
        $this->location(['name' => 'Blok Lama', 'is_active' => false]);
        $headers = $this->mobileHeaders($this->sitiAccount);

        $this->withHeaders($headers)->getJson('/api/v1/mobile/today')
            ->assertOk()
            ->assertJsonPath('data.date', '2026-11-03')
            ->assertJsonPath('data.shift.start_time', '08:00')
            ->assertJsonPath('data.shift.checkin_open', '06:00')
            ->assertJsonPath('data.shift.checkin_close', '16:00')
            ->assertJsonPath('data.shift.on_time_until', '08:10')
            ->assertJsonPath('data.clock_in.label', 'Tepat waktu')
            ->assertJsonPath('data.clock_out', null)
            ->assertJsonPath('data.month_summary.present_days', 1);

        $this->withHeaders($headers)->getJson('/api/v1/mobile/work-locations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kebun Blok A');

        $this->withHeaders($headers)->getJson('/api/v1/mobile/attendance-history?month=2026-11')
            ->assertOk()
            ->assertJsonPath('data.summary.worked_days', 1)
            ->assertJsonPath('data.days.0.date', '2026-11-03')
            ->assertJsonPath('data.days.0.code', 'K')
            ->assertJsonPath('data.days.0.recorded_by', 'Diri sendiri');

        $this->withHeaders($headers)->getJson('/api/v1/mobile/attendance-history/2026-11-03')
            ->assertOk()
            ->assertJsonPath('data.events.0.event_type', 'clock_in')
            ->assertJsonPath('data.events.0.work_location.name', 'Kebun Blok A');

        $this->withHeaders($headers)->getJson('/api/v1/mobile/attendance-history/2026-11-20')
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');

        $this->withHeaders($headers)->getJson('/api/v1/mobile/schedules?from=2026-11-02&to=2026-11-05')
            ->assertOk()
            ->assertJsonCount(4, 'data.items')
            ->assertJsonPath('data.items.1.shift_code', 'P')
            ->assertJsonPath('data.items.3.is_off', true)
            ->assertJsonPath('data.work_group.locations.0', 'Kebun Blok A');
    }

    public function test_flagged_list_review_and_manual_correction(): void
    {
        $outside = $this->event(['latitude' => -6.7690]);
        $this->send([$outside]);
        $this->at('2026-11-03 16:30:00');
        $offline = $this->event(['event_type' => 'clock_out', 'is_offline' => true, 'device_time' => '2026-11-03T16:10:00+07:00']);
        $this->send([$offline]);

        Auth::forgetGuards();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/flagged-attendances?period=2026-11')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 2)
            ->assertJsonPath('data.items.0.id', $offline['id'])
            ->assertJsonPath('data.items.0.sync_delay_minutes', 20)
            ->assertJsonPath('data.items.1.location.name', 'Kebun Blok A')
            ->assertJsonPath('data.items.1.review.status', 'pending');

        $this->getJson('/api/v1/flagged-attendances?period=2026-11&flags[]=outside_area')->assertJsonPath('data.meta.total', 1);

        $this->getJson('/api/v1/flagged-attendances/summary?period=2026-11')
            ->assertOk()
            ->assertJsonPath('data.by_flag.outside_area', 1)
            ->assertJsonPath('data.by_flag.offline', 1)
            ->assertJsonPath('data.unreviewed', 2)
            ->assertJsonPath('data.average_offline_sync_delay_minutes', 20);

        $this->postJson('/api/v1/flagged-attendances/review', ['ids' => [$outside['id']], 'note' => 'Lokasi blok baru'])
            ->assertOk();
        $this->assertSame('reviewed', AttendanceEventReview::query()->find($outside['id'])->status->value);

        // Koreksi manual hari itu → tanda yang belum ditinjau otomatis "corrected".
        app(AttendanceDayService::class)->write($this->siti->id, '2026-11-03', ['status_code' => 'S'], AttendanceSource::Manual);
        $this->assertSame('corrected', AttendanceEventReview::query()->find($offline['id'])->status->value);
        $this->assertSame('reviewed', AttendanceEventReview::query()->find($outside['id'])->status->value);
    }

    public function test_sub_unit_admin_only_sees_flags_of_managed_employees(): void
    {
        $this->send([$this->event(['latitude' => -6.7690])]);
        $other = SubUnit::factory()->create();

        // Admin sub unit yang sama tetapi tidak mengelola Siti: tidak terlihat.
        Auth::forgetGuards();
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->subUnit)->create());
        $this->getJson('/api/v1/flagged-attendances?period=2026-11')->assertOk()->assertJsonPath('data.meta.total', 0);
        $id = AttendanceEvent::query()->value('id');
        $this->postJson('/api/v1/flagged-attendances/review', ['ids' => [$id]])->assertForbidden();

        // Admin sub unit lain yang mengelola Siti: terlihat.
        Auth::forgetGuards();
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($other)->create(), $this->siti));
        $this->getJson('/api/v1/flagged-attendances?period=2026-11')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->postJson('/api/v1/flagged-attendances/review', ['ids' => [$id]])->assertOk();
    }
}
