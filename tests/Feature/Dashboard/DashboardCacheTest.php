<?php

namespace Tests\Feature\Dashboard;

use App\Models\EmployeeWageScheme;
use App\Models\PayrollDeduction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cache hitungan bulanan dashboard (DashboardCache): angka tetap sama dengan Daftar Upah setelah data berubah,
 * dan cache tidak tercampur antarcakupan sub unit. Data uji di DashboardTestHelpers (Oktober 2026).
 */
class DashboardCacheTest extends TestCase
{
    use DashboardTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedDashboardScenario();
    }

    public function test_second_request_reads_the_cache(): void
    {
        $expected = $this->payrollTotal('2026-10');
        $this->widget('payroll.kpi_net');
        $this->widget('summary.attendance');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($expected, $this->widget('payroll.kpi_net')['data']['value']);
        $this->assertSame(22, array_column($this->widget('summary.attendance')['data']['breakdown'], 'value', 'key')['K']);
        $sourceQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql) => str_contains($sql, 'attendance_days') || str_contains($sql, 'overtime_entries') || str_contains($sql, 'payroll_deductions'));

        $this->assertCount(0, $sourceQueries);
    }

    public function test_cached_numbers_follow_data_changes(): void
    {
        $assertSameAsPayroll = function (): void {
            $this->assertSame($this->payrollTotal('2026-10'), $this->widget('payroll.kpi_net')['data']['value']);
        };
        $assertSameAsPayroll();
        $before = $this->widget('payroll.kpi_net')['data']['value'];

        // Absensi lewat tulisan massal (tanpa event model).
        $this->storeCode($this->ani, '2026-10-23', 'K');
        $assertSameAsPayroll();
        $this->assertSame(23, array_column($this->widget('summary.attendance')['data']['breakdown'], 'value', 'key')['K']);

        // Lembur, potongan (versi bulan) dan skema upah (versi semua bulan).
        $this->storeOvertime($this->ani, '2026-10-06', '17:00', '18:00');
        $assertSameAsPayroll();
        $this->assertSame(3.0, (float) $this->widget('summary.overtime')['data']['value']);
        PayrollDeduction::query()->create(['period' => '2026-10', 'employee_id' => $this->ani->id, 'bpjs' => 50_000, 'pph21' => 0, 'unit' => 0]);
        $assertSameAsPayroll();
        $this->raiseAniIncentive();
        $assertSameAsPayroll();

        $this->assertNotSame($before, $this->widget('payroll.kpi_net')['data']['value']);
    }

    public function test_locked_month_uses_snapshot_and_unlock_recomputes(): void
    {
        $this->postJson('/api/v1/payroll/lock', ['period' => '2026-10'])->assertOk();
        $locked = $this->widget('payroll.kpi_net')['data']['value'];
        $this->assertSame($this->payrollTotal('2026-10'), $locked);

        // Data dasar berubah: periode dikunci tetap memakai potret.
        $this->raiseAniIncentive();
        $this->assertSame($locked, $this->widget('payroll.kpi_net')['data']['value']);

        $this->postJson('/api/v1/payroll/unlock', ['period' => '2026-10', 'reason' => 'Koreksi'])->assertOk();
        $this->assertSame($locked + 5_000, $this->widget('payroll.kpi_net')['data']['value']);
        $this->assertSame($this->payrollTotal('2026-10'), $this->widget('payroll.kpi_net')['data']['value']);
    }

    public function test_cache_is_separate_per_sub_unit_scope(): void
    {
        $admin = User::factory()->create();
        $full = $this->widget('payroll.kpi_net')['data']['value'];
        $aniNet = (int) collect($this->getJson('/api/v1/payroll?period=2026-10')->json('data.rows'))->firstWhere('employee_id', $this->ani->id)['net'];

        $subUnitAdmin = $this->manageEmployees(User::factory()->subUnitAdmin($this->ani->assignments()->first()->subUnit)->create(), $this->ani);
        Sanctum::actingAs($subUnitAdmin);
        $this->assertSame($aniNet, $this->widget('payroll.kpi_net')['data']['value']);

        Sanctum::actingAs($admin);
        $this->assertSame($full, $this->widget('payroll.kpi_net')['data']['value']);
        $this->assertNotSame($full, $aniNet);

        // Daftar karyawan dikelola berubah = cakupan cache berubah (tidak memakai hasil lama).
        $subUnitAdmin->managedEmployees()->detach();
        Sanctum::actingAs($subUnitAdmin);
        $this->assertSame(0, $this->widget('payroll.kpi_net')['data']['value']);
    }

    /** Skema upah hanya bisa ditambah: skema baru berlaku 1 Okt 2026 dengan Insentif 30.000 (sebelumnya 25.000). */
    private function raiseAniIncentive(): void
    {
        $scheme = EmployeeWageScheme::query()->where('employee_id', $this->ani->id)->first();
        EmployeeWageScheme::query()->create([
            ...collect($scheme->getAttributes())->except(['id', 'created_at', 'updated_at'])->all(),
            'incentive' => 30_000,
            'effective_date' => '2026-10-01',
        ]);
    }
}
