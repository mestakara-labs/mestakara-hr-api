<?php

namespace Tests\Feature\Attendance;

use App\Enums\AttendanceSource;
use App\Models\Employee;
use App\Models\FingerprintConversionSetting;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Mobile\MobileTestHelpers;
use Tests\TestCase;

/**
 * Pratinjau Konversi Finger Print (GET /fingerprint-conversions/{id}/preview): ada scan = K, tanpa scan
 * (kode Excel selain K dibiarkan -> L dari Jadwal Kerja -> kosong), mobile / manual diganti K bila ada scan, scan pulang
 * shift malam dipindah ke hari sebelumnya mengikuti jadwal, dan peringatan scan dini hari tanpa jadwal.
 */
class FingerprintPreviewTest extends TestCase
{
    use AttendanceTestHelpers, FingerprintTestHelpers, MobileTestHelpers, RefreshDatabase;

    private Employee $ani;

    /** Alamat pratinjau konversi terakhir yang diunggah preview(). */
    private string $lastPreviewUrl = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        Storage::fake(config('hr.file_disk'));
        Sanctum::actingAs(User::factory()->create(['name' => 'Admin SDM']));
        $this->ani = $this->casual('ANI SURYANI', '1218');
    }

    public function test_scan_writes_k_and_days_without_scan_follow_the_excel_rules(): void
    {
        $this->storeCode($this->ani, '2026-10-03', 'K');
        $this->storeCode($this->ani, '2026-10-04', 'S');
        $this->storeCode($this->ani, '2026-10-05', 'S');

        $response = $this->preview([
            '2026-10-02' => ['07:00', '15:00'],
            '2026-10-05' => ['07:10'],
        ]);

        $this->assertCell($response, '2026-10-02', ['code' => 'K', 'source' => 'finger_print', 'flag' => null, 'scans' => ['07:00', '15:00']]);
        // K Excel di tanggal tanpa scan dikosongkan; kode Excel selain K dibiarkan; scan menggantikan Excel.
        $this->assertCell($response, '2026-10-03', ['code' => null, 'source' => null]);
        $this->assertCell($response, '2026-10-04', ['code' => 'S', 'source' => 'import_excel', 'flag' => null]);
        $this->assertCell($response, '2026-10-05', ['code' => 'K', 'source' => 'finger_print']);
        $response->assertJsonPath('data.rows.0.totals', ['k' => 2, 'l' => 0, 'i_s' => 1])
            ->assertJsonPath('data.rows.0.machine_id', '1218')
            ->assertJsonPath('data.rows.0.employee.name', 'ANI SURYANI')
            ->assertJsonPath('data.summary.k_days', 2)
            ->assertJsonPath('data.summary.employees_filled', 1)
            ->assertJsonPath('data.summary.auto_count', 1)
            ->assertJsonCount(31, 'data.dates')
            ->assertJsonMissingPath('data.rows.0._over_limit');
    }

    public function test_scan_replaces_mobile_and_manual_days_and_days_without_scan_are_kept(): void
    {
        $this->storeCode($this->ani, '2026-10-06', 'K', AttendanceSource::Mobile);
        $this->storeCode($this->ani, '2026-10-07', 'S', AttendanceSource::Manual);
        $this->storeCode($this->ani, '2026-10-08', 'I', AttendanceSource::Mobile);
        $this->storeCode($this->ani, '2026-10-09', 'C', AttendanceSource::Manual);

        $response = $this->preview(['2026-10-06' => ['07:00'], '2026-10-07' => ['07:00'], '2026-10-08' => ['07:00']]);

        // Sudah K dari mobile: sama, dibiarkan. Ada scan & kode lain: DIGANTI K (conflict). Tanpa scan: dibiarkan.
        $this->assertCell($response, '2026-10-06', ['code' => 'K', 'source' => 'mobile', 'flag' => 'from_mobile']);
        $this->assertCell($response, '2026-10-07', ['code' => 'K', 'source' => 'finger_print', 'flag' => 'conflict', 'scans' => ['07:00']]);
        $this->assertCell($response, '2026-10-08', ['code' => 'K', 'source' => 'finger_print', 'flag' => 'conflict']);
        $this->assertCell($response, '2026-10-09', ['code' => 'C', 'source' => 'manual', 'flag' => null]);
        $response->assertJsonPath('data.summary.conflict_count', 2)
            ->assertJsonPath('data.summary.k_days', 3);
    }

    public function test_day_off_in_work_schedule_without_scan_becomes_l(): void
    {
        $group = $this->workGroupWithSchedule(SubUnit::factory()->create(), [$this->ani], ['2026-10-09']);
        $this->scheduleDay($group, $group->members()->sole(), '2026-10-08', null);

        $response = $this->preview(['2026-10-01' => ['07:00']]);

        $this->assertCell($response, '2026-10-08', ['code' => 'L', 'source' => 'finger_print']);
        // Hari kerja tanpa scan tetap kosong.
        $this->assertCell($response, '2026-10-09', ['code' => null]);
        $response->assertJsonPath('data.summary.l_days_from_schedule', 1)
            ->assertJsonPath('data.rows.0.totals.l', 1);
    }

    public function test_night_shift_check_out_scan_counts_for_the_previous_day(): void
    {
        $this->workGroupWithSchedule(SubUnit::factory()->create(), [$this->ani], ['2026-10-09'], start: '22:00', end: '06:00');

        $response = $this->preview(['2026-10-09' => ['21:55'], '2026-10-10' => ['06:05']]);

        $this->assertCell($response, '2026-10-09', ['code' => 'K', 'flag' => 'carried_over', 'scans' => ['21:55'], 'carried_scans' => ['06:05']]);
        $this->assertCell($response, '2026-10-10', ['code' => null, 'scans' => []]);
        $response->assertJsonPath('data.summary.carried_over_scans', 1)
            ->assertJsonPath('data.summary.k_days', 1);

        // Aturan dimatikan: scan tetap di tanggalnya.
        FingerprintConversionSetting::current()->update(['night_shift_carry_over' => false]);
        $this->assertCell($this->getJson($this->lastPreviewUrl), '2026-10-10', ['code' => 'K', 'scans' => ['06:05']]);
    }

    public function test_scan_on_the_next_shift_window_stays_on_its_own_day(): void
    {
        // Shift malam 9 Okt sampai 06:00 (+4 jam jendela pulang); 10 Okt shift pagi 08:00 (jendela masuk mulai 06:00).
        $night = $this->workGroupWithSchedule(SubUnit::factory()->create(), [$this->ani], ['2026-10-09'], start: '22:00', end: '06:00');
        $this->workGroupWithSchedule(SubUnit::factory()->create(), [$this->ani], ['2026-10-10']);

        $response = $this->preview(['2026-10-09' => ['22:01'], '2026-10-10' => ['05:59', '06:30', '16:00']]);

        $this->assertCell($response, '2026-10-09', ['carried_scans' => ['05:59']]);
        $this->assertCell($response, '2026-10-10', ['code' => 'K', 'scans' => ['06:30', '16:00']]);
        $this->assertNotNull($night);
    }

    public function test_scan_before_the_file_range_night_shift_is_dropped(): void
    {
        $this->workGroupWithSchedule(SubUnit::factory()->create(), [$this->ani], ['2026-09-30'], start: '22:00', end: '06:00');

        $response = $this->preview(['2026-10-01' => ['05:50']]);

        $this->assertCell($response, '2026-10-01', ['code' => null, 'scans' => []]);
        $response->assertJsonPath('data.summary.dropped_scans', 1);
    }

    public function test_early_scan_without_night_shift_schedule_is_flagged_and_filterable(): void
    {
        $this->casual('BUDI SANTOSO', '7530');

        $response = $this->preview(['2026-10-11' => ['02:30', '10:00']], [
            ['machine_id' => '7530', 'machine_name' => 'BUDI SANTOSO', 'scans' => ['2026-10-11' => ['07:00']]],
        ]);

        $this->assertCell($response, '2026-10-11', ['code' => 'K', 'flag' => 'night_scan_no_schedule']);
        $response->assertJsonPath('data.summary.night_scan_no_schedule', 1)
            ->assertJsonPath('data.meta.total', 2);

        $this->getJson($this->lastPreviewUrl.'?flag=night_scan_no_schedule')
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.rows.0.employee.name', 'ANI SURYANI');
        $this->getJson($this->lastPreviewUrl.'?search=budi')->assertJsonPath('data.rows.0.employee.name', 'BUDI SANTOSO');
    }

    /**
     * Unggah file berisi Ani (ID 1218) + baris lain, lalu buka pratinjaunya.
     *
     * @param  array<string, list<string>>  $aniScans
     * @param  list<array<string, mixed>>  $otherRows
     */
    private function preview(array $aniScans, array $otherRows = []): TestResponse
    {
        $id = $this->uploadFingerprint([
            ['machine_id' => '1218', 'machine_name' => 'ANI SURYANI', 'scans' => $aniScans],
            ...$otherRows,
        ])->assertCreated()->json('data.id');
        $this->lastPreviewUrl = "/api/v1/fingerprint-conversions/{$id}/preview";

        return $this->getJson($this->lastPreviewUrl)->assertOk();
    }

    /** @param  array<string, mixed>  $expected */
    private function assertCell(TestResponse $response, string $date, array $expected): void
    {
        $row = collect($response->json('data.rows'))->firstWhere('employee.id', $this->ani->id);
        $cell = collect($row['cells'])->firstWhere('date', $date);

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $cell[$key], "{$date}.{$key}");
        }
    }
}
