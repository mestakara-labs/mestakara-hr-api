<?php

namespace Tests\Feature\Attendance;

use App\Enums\FingerprintConversionStatus;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\FingerprintConversion;
use App\Models\User;
use App\Services\Attendance\AttendanceListLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Konversi Finger Print kelompok "Semua karyawan" (all = Casual + Daily Worker): pencocokan, supersede "mencakup",
 * batalkan silang, KPI riwayat dari Daftar Hadir (tidak dobel), dan ekspor per kategori.
 */
class FingerprintAllGroupTest extends TestCase
{
    use AttendanceTestHelpers, FingerprintTestHelpers, RefreshDatabase;

    private Employee $ani;

    private Employee $dedi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 10:00:00');
        Storage::fake(config('hr.file_disk'));
        Sanctum::actingAs(User::factory()->create(['name' => 'Admin SDM']));
        $this->ani = $this->casual('ANI SURYANI', '1218');
        $this->dedi = $this->casual('DEDI DW', '3001', 'Karyawan Daily Worker');
    }

    public function test_all_group_matches_casual_and_daily_worker_but_not_permanent_staff(): void
    {
        $this->casual('TONI TETAP', '5001', 'Karyawan Tetap');

        $id = $this->convert('all', ['1218', '3001', '5001'])
            ->assertJsonPath('data.employee_category', 'all')
            ->json('data.id');

        $results = collect($this->getJson("/api/v1/fingerprint-conversions/{$id}/matches")->json('data.rows'))->pluck('result', 'machine_id');
        $this->assertSame(['1218' => 'auto_registration', '3001' => 'auto_registration', '5001' => 'skipped_not_in_category'], $results->all());
        $this->getJson("/api/v1/fingerprint-conversions/{$id}/preview")->assertJsonPath('data.meta.total', 2);
    }

    public function test_all_supersedes_every_group_but_casual_only_supersedes_casual(): void
    {
        $casual = $this->convert('casual', ['1218'])->json('data.id');
        $this->postJson("/api/v1/fingerprint-conversions/{$casual}/apply")->assertOk();
        $dw = $this->convert('daily_worker', ['3001'])->json('data.id');
        $this->postJson("/api/v1/fingerprint-conversions/{$dw}/apply")->assertOk()->assertJsonPath('data.superseded', null);

        $all = $this->convert('all', ['1218', '3001'])->json('data.id');
        $this->postJson("/api/v1/fingerprint-conversions/{$all}/apply")->assertOk()->assertJsonCount(2, 'data.superseded_conversions');
        $this->assertSame([FingerprintConversionStatus::Superseded, FingerprintConversionStatus::Superseded], [
            FingerprintConversion::findOrFail($casual)->status, FingerprintConversion::findOrFail($dw)->status,
        ]);

        // Casual setelah "all": "all" tetap diterapkan; hari Casual milik konversi terakhir.
        $casualAgain = $this->convert('casual', ['1218'], '2026-10-03')->json('data.id');
        $this->postJson("/api/v1/fingerprint-conversions/{$casualAgain}/apply")->assertOk()->assertJsonPath('data.superseded', null);
        $this->assertSame(FingerprintConversionStatus::Applied, FingerprintConversion::findOrFail($all)->status);
        $this->assertSame(['2026-10-03'], $this->dates($this->ani));

        // Batalkan Casual: hari Ani kembali ke isi dari konversi "all".
        $this->postJson("/api/v1/fingerprint-conversions/{$casualAgain}/cancel-apply")
            ->assertOk()
            ->assertJsonPath('data.reactivated', null);
        $this->assertSame(['2026-10-02'], $this->dates($this->ani));
        // Penanda tetap konversi Casual pertama: "all" menulis isi yang sama (Tidak Berubah) sehingga tidak menandai ulang.
        $this->assertSame($casual, AttendanceDay::query()->where('employee_id', $this->ani->id)->value('fingerprint_conversion_id'));

        // Batalkan "all": Casual & Daily Worker yang digantikan aktif kembali.
        $this->postJson("/api/v1/fingerprint-conversions/{$all}/cancel-apply")
            ->assertOk()
            ->assertJsonCount(2, 'data.reactivated_conversions')
            ->assertJsonPath('data.reactivated.id', fn (string $id) => in_array($id, [$casual, $dw], true));
        $this->assertSame([FingerprintConversionStatus::Applied, FingerprintConversionStatus::Applied], [
            FingerprintConversion::findOrFail($casual)->status, FingerprintConversion::findOrFail($dw)->status,
        ]);
    }

    public function test_history_kpi_counts_finger_print_days_once_and_filters_by_group(): void
    {
        $all = $this->convert('all', ['1218', '3001'])->json('data.id');
        $this->postJson("/api/v1/fingerprint-conversions/{$all}/apply")->assertOk();
        $casual = $this->convert('casual', ['1218'])->json('data.id');
        $this->postJson("/api/v1/fingerprint-conversions/{$casual}/apply")->assertOk();

        $this->getJson('/api/v1/fingerprint-conversions?period=2026-10')
            ->assertJsonPath('data.kpi.conversions', 2)
            ->assertJsonPath('data.kpi.applied', 2)
            ->assertJsonPath('data.kpi.employees_filled', 2)
            ->assertJsonPath('data.kpi.k_days', 2)
            ->assertJsonPath('data.kpi.active_employees', 2);

        $this->getJson('/api/v1/fingerprint-conversions?period=2026-10&employee_category=all')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $all);
        $this->getJson('/api/v1/fingerprint-conversions?period=2026-10&employee_category=casual')
            ->assertJsonPath('data.kpi.employees_filled', 1)
            ->assertJsonPath('data.kpi.active_employees', 1);
    }

    public function test_export_of_all_group_requires_a_category_and_writes_one_file_per_category(): void
    {
        $all = $this->convert('all', ['1218', '3001'])->json('data.id');

        $this->getJson("/api/v1/fingerprint-conversions/{$all}/export")
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_category.0', 'Pilih kategori yang diekspor: Casual atau Daily Worker');

        $casual = $this->spreadsheetOf($this->get("/api/v1/fingerprint-conversions/{$all}/export?employee_category=casual")
            ->assertOk()
            ->assertDownload('Daftar Hadir Finger Print Karyawan Casual - Oktober 2026.xlsx'));
        $this->attendanceRow($casual->getSheetByName(AttendanceListLayout::SHEET_TITLE), $this->ani);

        $this->get("/api/v1/fingerprint-conversions/{$all}/export?employee_category=daily_worker")
            ->assertOk()
            ->assertDownload('Daftar Hadir Finger Print Karyawan Daily Worker - Oktober 2026.xlsx');

        $casualOnly = $this->convert('casual', ['1218'])->json('data.id');
        $this->getJson("/api/v1/fingerprint-conversions/{$casualOnly}/export?employee_category=daily_worker")
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_category.0', 'Kategori harus sama dengan kelompok konversi');
    }

    /** @param  list<string>  $machineIds  satu scan tiap ID pada $date */
    private function convert(string $group, array $machineIds, string $date = '2026-10-02'): TestResponse
    {
        return $this->uploadFingerprint(
            array_map(fn (string $id) => ['machine_id' => $id, 'scans' => [$date => ['07:00']]], $machineIds),
            category: $group,
        )->assertCreated();
    }

    /** @return list<string> tanggal Daftar Hadir karyawan itu */
    private function dates(Employee $employee): array
    {
        return AttendanceDay::query()->where('employee_id', $employee->id)->orderBy('date')->get()
            ->map(fn (AttendanceDay $day) => $day->date->toDateString())->all();
    }
}
