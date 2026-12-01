<?php

namespace Tests\Feature\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\FingerprintConversionStatus;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayReference;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\FingerprintConversion;
use App\Models\PayrollPeriod;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\Attendance\AttendanceListLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Mobile\MobileTestHelpers;
use Tests\TestCase;

/**
 * Terapkan & batalkan penerapan Konversi Finger Print: penulisan ke Daftar Hadir (sumber finger_print), hari yang
 * diganti bila ada scan (referensi), konversi lama digantikan, pemulihan isi sebelumnya, konversi lama aktif kembali, periode dikunci,
 * dan Log Audit.
 */
class FingerprintApplyTest extends TestCase
{
    use AttendanceTestHelpers, FingerprintTestHelpers, MobileTestHelpers, RefreshDatabase;

    private Employee $ani;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        Storage::fake(config('hr.file_disk'));
        Sanctum::actingAs(User::factory()->create(['name' => 'Admin SDM']));
        $this->ani = $this->casual('ANI SURYANI', '1218');
    }

    public function test_apply_writes_the_preview_and_replaces_other_sources_on_scanned_days(): void
    {
        $this->storeCode($this->ani, '2026-10-03', 'K');                              // Excel K tanpa scan -> dikosongkan
        $this->storeCode($this->ani, '2026-10-04', 'S');                              // Excel S tanpa scan -> dibiarkan
        $this->storeCode($this->ani, '2026-10-06', 'S', AttendanceSource::Manual);    // manual + scan -> diganti K
        $this->storeCode($this->ani, '2026-10-07', 'K', AttendanceSource::Mobile);    // mobile K tanpa scan -> dibiarkan (from_mobile)
        $group = $this->workGroupWithSchedule(SubUnit::factory()->create(), [$this->ani], ['2026-10-09']);
        $this->scheduleDay($group, $group->members()->sole(), '2026-10-08', null);    // libur -> L

        $id = $this->convert(['2026-10-02' => ['07:00', '15:00'], '2026-10-06' => ['07:00']]);

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")
            ->assertOk()
            ->assertJsonPath('data.employees_filled', 1)
            ->assertJsonPath('data.active_employees', 1)
            ->assertJsonPath('data.k_days', 3)
            ->assertJsonPath('data.kept_days', 1)
            ->assertJsonPath('data.conflict_count', 1)
            ->assertJsonPath('data.unknown_id_count', 0)
            ->assertJsonPath('data.superseded', null)
            ->assertJsonPath('data.applied_by.name', 'Admin SDM');

        $this->assertSame(
            ['2026-10-02' => 'K finger_print', '2026-10-04' => 'S import_excel', '2026-10-06' => 'K finger_print', '2026-10-07' => 'K mobile', '2026-10-08' => 'L finger_print'],
            $this->days(),
        );
        // Isi yang diganti jadi referensi: koreksi manual (tgl 6) & Excel K yang dikosongkan (tgl 3).
        $this->assertSame(['03 import_excel K', '06 manual S'], AttendanceDayReference::query()->orderBy('date')->get()
            ->map(fn (AttendanceDayReference $reference) => $reference->date->format('d').' '.$reference->source->value.' '.$reference->status_code->value)->all());
        $this->assertSame([$id], AttendanceDayReference::query()->distinct()->pluck('replaced_by_conversion_id')->all());
        $this->assertSame($id, AttendanceDay::query()->whereDate('date', '2026-10-02')->value('fingerprint_conversion_id'));

        $conversion = FingerprintConversion::findOrFail($id);
        $this->assertSame(FingerprintConversionStatus::Applied, $conversion->status);
        $this->assertSame(['night_shift_carry_over' => true], $conversion->rules_snapshot);
        $this->assertSame(4, $conversion->days()->count());   // 02 dibuat, 03 dihapus, 06 diubah, 08 dibuat
        $this->getJson("/api/v1/fingerprint-conversions/{$id}")
            ->assertJsonPath('data.status', 'applied')
            ->assertJsonPath('data.apply_result.k_days', 3)
            ->assertJsonPath('data.k_days', 3);
        $this->assertTrue(AuditLog::query()->where('entity_type', AuditEntity::FingerprintConversion)->where('action', AuditAction::Applied)->exists());

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")
            ->assertUnprocessable()
            ->assertJsonPath('errors.conversion.0', 'Hanya draf yang bisa diterapkan.');
    }

    public function test_new_conversion_supersedes_and_cancel_restores_and_reactivates_the_old_one(): void
    {
        $first = $this->convert(['2026-10-02' => ['07:00'], '2026-10-03' => ['07:00']]);
        $this->postJson("/api/v1/fingerprint-conversions/{$first}/apply")->assertOk();

        $second = $this->convert(['2026-10-02' => ['07:00'], '2026-10-05' => ['07:00']]);
        $this->postJson("/api/v1/fingerprint-conversions/{$second}/apply")
            ->assertOk()
            ->assertJsonPath('data.superseded.id', $first);

        $this->assertSame(['2026-10-02' => 'K finger_print', '2026-10-05' => 'K finger_print'], $this->days());
        $this->assertSame(FingerprintConversionStatus::Superseded, FingerprintConversion::findOrFail($first)->status);

        $this->postJson("/api/v1/fingerprint-conversions/{$second}/cancel-apply")
            ->assertOk()
            ->assertJsonPath('data.restored_days', 2)   // 03 dikembalikan, 05 dihapus (02 tidak berubah)
            ->assertJsonPath('data.skipped_days', 0)
            ->assertJsonPath('data.reactivated.id', $first);

        $this->assertSame(['2026-10-02' => 'K finger_print', '2026-10-03' => 'K finger_print'], $this->days());
        $this->assertSame($first, AttendanceDay::query()->whereDate('date', '2026-10-03')->value('fingerprint_conversion_id'));
        $this->assertSame(FingerprintConversionStatus::Applied, FingerprintConversion::findOrFail($first)->status);
        $this->assertSame(FingerprintConversionStatus::Draft, FingerprintConversion::findOrFail($second)->status);
        $this->assertSame(0, FingerprintConversion::findOrFail($second)->days()->count());
    }

    public function test_cancel_restores_replaced_mobile_and_manual_days_and_removes_their_references(): void
    {
        $this->storeCode($this->ani, '2026-10-02', 'S', AttendanceSource::Manual);
        $this->storeCode($this->ani, '2026-10-03', 'I', AttendanceSource::Mobile);
        $id = $this->convert(['2026-10-02' => ['07:00'], '2026-10-03' => ['07:00']]);
        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")->assertOk()->assertJsonPath('data.conflict_count', 2);
        $this->assertSame(['2026-10-02' => 'K finger_print', '2026-10-03' => 'K finger_print'], $this->days());
        $this->assertSame(2, AttendanceDayReference::count());

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/cancel-apply")
            ->assertOk()
            ->assertJsonPath('data.restored_days', 2)
            ->assertJsonPath('data.skipped_days', 0);

        $this->assertSame(['2026-10-02' => 'S manual', '2026-10-03' => 'I mobile'], $this->days());
        $this->assertSame(0, AttendanceDayReference::count());
    }

    public function test_cancel_skips_days_changed_by_another_source_after_apply(): void
    {
        $this->storeCode($this->ani, '2026-10-03', 'K');
        $id = $this->convert(['2026-10-02' => ['07:00']]);
        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")->assertOk();
        $this->storeCode($this->ani, '2026-10-02', 'S', AttendanceSource::Manual);

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/cancel-apply")
            ->assertOk()
            ->assertJsonPath('data.restored_days', 1)    // K Excel 03 dikembalikan
            ->assertJsonPath('data.skipped_days', 1)     // 02 sudah dikoreksi manual
            ->assertJsonPath('data.reactivated', null);

        $this->assertSame(['2026-10-02' => 'S manual', '2026-10-03' => 'K import_excel'], $this->days());
    }

    public function test_locked_period_rejects_apply_and_cancel(): void
    {
        $id = $this->convert(['2026-10-02' => ['07:00']]);
        PayrollPeriod::create(['period' => '2026-10', 'status' => PayrollPeriodStatus::Locked]);

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'period_locked');
        $this->assertSame(0, AttendanceDay::count());

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/cancel-apply")
            ->assertUnprocessable()
            ->assertJsonPath('errors.conversion.0', 'Hanya konversi yang sedang diterapkan yang bisa dibatalkan.');
    }

    public function test_sub_unit_admin_cannot_apply_another_sub_units_conversion(): void
    {
        $id = $this->convert(['2026-10-02' => ['07:00']]);
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin(SubUnit::factory()->create())->create(), $this->ani));

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")->assertForbidden();
        $this->assertSame(0, AttendanceDay::count());
    }

    public function test_export_is_a_reuploadable_attendance_list_with_the_conversion_codes(): void
    {
        $this->storeCode($this->ani, '2026-10-03', 'S');    // Unggah Daftar Hadir, tanpa scan: tidak ikut diekspor
        $this->storeCode($this->ani, '2026-10-25', 'S');    // Unggah Daftar Hadir di luar rentang file: tidak ikut
        $this->storeCode($this->ani, '2026-10-26', 'I', AttendanceSource::Manual);   // input manual: ikut
        $id = $this->uploadFingerprint(
            [['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => ['2026-10-02' => ['07:00']]]],
            start: '2026-10-01',
            end: '2026-10-20',
        )->json('data.id');

        $response = $this->get("/api/v1/fingerprint-conversions/{$id}/export")
            ->assertOk()
            ->assertDownload('Daftar Hadir Finger Print Karyawan Casual - Oktober 2026.xlsx');

        $spreadsheet = $this->spreadsheetOf($response);
        $sheet = $spreadsheet->getSheetByName(AttendanceListLayout::SHEET_TITLE);
        $row = $this->attendanceRow($sheet, $this->ani);
        $codes = collect(range(1, 31))
            ->mapWithKeys(fn (int $day) => [$day => (string) $sheet->getCell(AttendanceListLayout::dateLetter($day).$row)->getValue()])
            ->filter()
            ->all();
        $this->assertSame([2 => 'K', 26 => 'I'], $codes);

        // Bisa diunggah ulang lewat Unggah Absensi.
        $this->preview($spreadsheet, 'daftar_hadir')->assertOk();
    }

    /** @param  array<string, list<string>>  $scans */
    public function test_a_file_covering_part_of_the_month_converts_with_the_remaining_dates_left_empty(): void
    {
        $this->storeCode($this->ani, '2026-10-29', 'S');   // tanggal di luar file: tidak disentuh, tampil apa adanya
        $id = $this->uploadFingerprint(
            [['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => ['2026-10-02' => ['07:00', '15:00'], '2026-10-27' => ['07:00']]]],
            end: '2026-10-27',
        )->assertCreated()->assertJsonPath('data.file_period_end', '2026-10-27')->json('data.id');

        $preview = $this->getJson("/api/v1/fingerprint-conversions/{$id}/preview")
            ->assertOk()
            ->assertJsonCount(31, 'data.dates')
            ->assertJsonPath('data.dates.30', '2026-10-31')
            ->assertJsonPath('data.summary.k_days', 2)
            ->assertJsonPath('data.rows.0.totals', ['k' => 2, 'l' => 0, 'i_s' => 0]);
        $cells = collect($preview->json('data.rows.0.cells'))->keyBy('date');
        $this->assertSame(['code' => 'K', 'flag' => null], array_intersect_key($cells['2026-10-27'], array_flip(['code', 'flag'])));
        $this->assertSame(['code' => null, 'flag' => 'outside_file', 'source' => null], array_intersect_key($cells['2026-10-28'], array_flip(['code', 'flag', 'source'])));
        $this->assertSame(['code' => 'S', 'flag' => 'outside_file', 'source' => 'import_excel'], array_intersect_key($cells['2026-10-29'], array_flip(['code', 'flag', 'source'])));

        $this->postJson("/api/v1/fingerprint-conversions/{$id}/apply")->assertOk()->assertJsonPath('data.k_days', 2)->assertJsonPath('data.kept_days', 0);

        $this->assertSame(['2026-10-02' => 'K finger_print', '2026-10-27' => 'K finger_print', '2026-10-29' => 'S import_excel'], $this->days());
    }

    private function convert(array $scans): string
    {
        return $this->uploadFingerprint([['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => $scans]])
            ->assertCreated()
            ->json('data.id');
    }

    /** @return array<string, string> tanggal => "kode sumber" */
    private function days(): array
    {
        return AttendanceDay::query()
            ->where('employee_id', $this->ani->id)
            ->orderBy('date')
            ->get()
            ->mapWithKeys(fn (AttendanceDay $day) => [$day->date->toDateString() => $day->status_code->value.' '.$day->source->value])
            ->all();
    }
}
