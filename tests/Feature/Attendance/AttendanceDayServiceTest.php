<?php

namespace Tests\Feature\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\FingerprintConversion;
use App\Models\OvertimeEntry;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Services\Attendance\AttendanceDayService;
use App\Services\Attendance\AttendanceSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Pengujian fondasi absensi: aturan prioritas sumber (manual > mobile > import_excel), konflik,
 * penguncian periode upah, data terakhir (tanpa riwayat perubahan), dan ringkasan untuk perhitungan upah.
 */
class AttendanceDayServiceTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceDayService $service;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());
        $this->service = app(AttendanceDayService::class);
        $this->employee = Employee::factory()->create(['employment_status' => 'Karyawan Casual', 'nik' => null]);
    }

    public function test_creates_a_day_with_last_editor_and_keeps_no_change_history(): void
    {
        $outcome = $this->write(['status_code' => 'K', 'clock_in_at' => '2026-10-01 07:02:00'], AttendanceSource::ImportExcel);

        $this->assertSame(AttendanceWriteOutcome::Created, $outcome);
        $day = AttendanceDay::sole();
        $this->assertSame('K', $day->status_code->value);
        $this->assertSame(AttendanceSource::ImportExcel, $day->source);
        $this->assertSame(auth()->id(), $day->updated_by);
        // Tabel riwayat perubahan sudah dihapus (hanya data terakhir yang disimpan).
        $this->assertFalse(Schema::hasTable('attendance_day_changes'));
    }

    public function test_same_content_is_unchanged(): void
    {
        $this->write(['status_code' => 'K'], AttendanceSource::ImportExcel);

        $this->assertSame(AttendanceWriteOutcome::Unchanged, $this->write(['status_code' => 'K'], AttendanceSource::ImportExcel));
    }

    public function test_update_keeps_only_the_last_data_and_last_editor(): void
    {
        $this->write(['status_code' => 'K', 'late_minutes' => 0], AttendanceSource::ImportExcel);
        $editor = User::factory()->subUnitAdmin()->create();
        Sanctum::actingAs($editor);

        $outcome = $this->write(['status_code' => 'S', 'late_minutes' => 15], AttendanceSource::ImportExcel);

        $this->assertSame(AttendanceWriteOutcome::Updated, $outcome);
        $day = AttendanceDay::sole();
        $this->assertSame(['S', 15, $editor->id], [$day->status_code->value, $day->late_minutes, $day->updated_by]);
    }

    public function test_source_priority_manual_over_mobile_over_import(): void
    {
        $this->write(['status_code' => 'K'], AttendanceSource::ImportExcel);

        // mobile mengalahkan impor Excel
        $this->assertSame(AttendanceWriteOutcome::Updated, $this->write(['status_code' => 'M'], AttendanceSource::Mobile));
        $this->assertSame(AttendanceSource::Mobile, AttendanceDay::sole()->source);

        // manual mengalahkan mobile
        $this->assertSame(AttendanceWriteOutcome::Updated, $this->write(['status_code' => 'I'], AttendanceSource::Manual));
        $this->assertSame(AttendanceSource::Manual, AttendanceDay::sole()->source);
    }

    public function test_weaker_source_with_different_content_is_a_conflict_and_does_not_overwrite(): void
    {
        $this->write(['status_code' => 'K'], AttendanceSource::Mobile);

        $this->assertSame(AttendanceWriteOutcome::Conflict, $this->write(['status_code' => 'M'], AttendanceSource::ImportExcel));
        $this->write(['status_code' => 'I'], AttendanceSource::Manual);
        $this->assertSame(AttendanceWriteOutcome::Conflict, $this->write(['status_code' => 'K'], AttendanceSource::Mobile));

        $this->assertSame('I', AttendanceDay::sole()->status_code->value);
    }

    public function test_locked_period_rejects_changes_from_any_source(): void
    {
        $this->write(['status_code' => 'K'], AttendanceSource::ImportExcel);
        PayrollPeriod::create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked, 'locked_at' => now()]);

        foreach ([AttendanceSource::ImportExcel, AttendanceSource::Mobile, AttendanceSource::Manual] as $source) {
            $this->assertSame(AttendanceWriteOutcome::Locked, $this->write(['status_code' => 'S'], $source));
        }
        $this->assertSame(AttendanceWriteOutcome::Locked, $this->service->write($this->employee->id, '2026-10-02', ['status_code' => 'K'], AttendanceSource::Mobile));

        $this->assertSame('K', AttendanceDay::sole()->status_code->value);

        // Bulan lain tidak terpengaruh.
        $this->assertSame(AttendanceWriteOutcome::Created, $this->service->write($this->employee->id, '2026-11-01', ['status_code' => 'K'], AttendanceSource::Mobile));
    }

    public function test_overtime_in_locked_period_cannot_be_added_or_changed(): void
    {
        $entry = $this->overtime('2026-10-03', 'reguler');
        PayrollPeriod::create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked]);

        try {
            $entry->update(['description' => 'Ubah']);
            $this->fail('Lembur di periode terkunci seharusnya tidak bisa diubah.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->expectException(HttpException::class);
        $this->overtime('2026-10-04', 'reguler');
    }

    public function test_summary_is_the_same_for_every_source(): void
    {
        $other = Employee::factory()->create();
        $this->service->write($this->employee->id, '2026-10-01', ['status_code' => 'K'], AttendanceSource::ImportExcel);
        $this->service->write($this->employee->id, '2026-10-02', ['status_code' => 'K'], AttendanceSource::Mobile);
        $this->service->write($this->employee->id, '2026-10-03', ['status_code' => 'S'], AttendanceSource::Manual);
        $this->service->write($this->employee->id, '2026-10-31', ['status_code' => 'K'], AttendanceSource::Mobile);
        $this->service->write($this->employee->id, '2026-11-01', ['status_code' => 'K'], AttendanceSource::Mobile);   // bulan lain
        $this->overtime('2026-10-03', 'reguler');
        $this->overtime('2026-10-05', 'dw');

        $summary = app(AttendanceSummaryService::class)->forPeriod('2026-10', [$this->employee->id, $other->id]);

        $this->assertSame(3, $summary[$this->employee->id]['paid_days']);
        $this->assertSame(1, $summary[$this->employee->id]['codes']['S']);
        $this->assertSame(0, $summary[$this->employee->id]['codes']['DW']);
        $this->assertSame(['date' => '2026-10-03', 'start_time' => '17:00', 'end_time' => '01:00', 'duration_minutes' => 480, 'description' => 'Persiapan acara'],
            $summary[$this->employee->id]['regular_overtime'][0]);
        $this->assertCount(1, $summary[$this->employee->id]['dw_overtime']);
        $this->assertSame(0, $summary[$other->id]['paid_days']);
        $this->assertSame([], $summary[$other->id]['regular_overtime']);
    }

    public function test_finger_print_and_excel_replace_each_other_and_mobile_wins_over_both(): void
    {
        $conversion = FingerprintConversion::factory()->create();
        $this->write(['status_code' => 'S'], AttendanceSource::ImportExcel);

        $outcome = $this->service->writeMany(
            [['employee_id' => $this->employee->id, 'date' => '2026-10-01', 'values' => ['status_code' => 'K']]],
            AttendanceSource::FingerPrint,
            conversion: $conversion,
        )[0];

        $this->assertSame(AttendanceWriteOutcome::Updated, $outcome);
        $day = AttendanceDay::sole();
        $this->assertSame([AttendanceSource::FingerPrint, $conversion->id], [$day->source, $day->fingerprint_conversion_id]);

        // Excel ditulis lagi: menang (setara), penanda konversi dikosongkan.
        $this->assertSame(AttendanceWriteOutcome::Updated, $this->write(['status_code' => 'I'], AttendanceSource::ImportExcel));
        $this->assertNull(AttendanceDay::sole()->fingerprint_conversion_id);

        $this->write(['status_code' => 'K'], AttendanceSource::Mobile);
        $this->assertSame(AttendanceWriteOutcome::Conflict, $this->write(['status_code' => 'L'], AttendanceSource::FingerPrint));
    }

    private function write(array $values, AttendanceSource $source): AttendanceWriteOutcome
    {
        return $this->service->write($this->employee->id, '2026-10-01', $values, $source);
    }

    private function overtime(string $date, string $type): OvertimeEntry
    {
        return OvertimeEntry::create([
            'employee_id' => $this->employee->id,
            'date' => $date,
            'start_time' => '17:00',
            'end_time' => '01:00',   // lewat tengah malam
            'duration_minutes' => OvertimeEntry::minutesBetween('17:00', '01:00'),
            'overtime_type' => $type,
            'description' => 'Persiapan acara',
            'source' => 'manual',
        ]);
    }
}
