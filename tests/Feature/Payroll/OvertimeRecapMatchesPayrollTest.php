<?php

namespace Tests\Feature\Payroll;

use App\Models\EmployeeWageScheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Dashboard\DashboardTestHelpers;
use Tests\TestCase;

/**
 * Rekap Lembur = lembur Daftar Upah (desain v2 Bagian N): sumbernya overtime_entries dari semua sumber, rupiah & menit
 * satu karyawan satu bulan sama dengan overtime_pay Daftar Upah (termasuk periode dikunci yang memakai potret).
 * Data: skenario Daftar Upah Oktober 2026 (Ani punya lembur Unggah Lembur 5 Okt 17:00–19:00).
 */
class OvertimeRecapMatchesPayrollTest extends TestCase
{
    use DashboardTestHelpers, RefreshDatabase;

    private const RANGE = 'date_from=2026-10-01&date_to=2026-10-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedDashboardScenario();
        // Dua baris di tanggal yang sama (dibayar per tanggal) + satu lembur DW.
        $this->storeOvertime($this->ani, '2026-10-05', '19:00', '20:30', source: 'manual');
        $this->storeOvertime($this->ani, '2026-10-12', '17:00', '18:30', 'dw', 'rekomendasi_sistem');
    }

    public function test_recap_reads_all_overtime_sources_and_matches_payroll(): void
    {
        $payroll = $this->payrollRow($this->ani->id);
        $this->assertGreaterThan(0, $payroll['regular_overtime_pay']);
        $this->assertGreaterThan(0, $payroll['dw_overtime_pay']);

        $detail = $this->getJson("/api/v1/overtime-recap/{$this->ani->id}?".self::RANGE)->assertOk()->json('data');
        $this->assertSame($payroll['overtime_pay'], $detail['summary']['total_cost']);
        $this->assertSame(120 + 90 + 90, $detail['summary']['approved_minutes']);
        $this->assertSame(['import_excel', 'manual', 'rekomendasi_sistem'], array_column($detail['items'], 'source'));
        $this->assertSame(['reguler', 'reguler', 'dw'], array_column($detail['items'], 'overtime_type'));
        $this->assertSame($payroll['dw_overtime_pay'], $detail['items'][2]['cost']);
        $this->assertSame($payroll['regular_overtime_pay'], $detail['items'][0]['cost'] + $detail['items'][1]['cost']);
        // Tanpa pengajuan: diajukan = disetujui = jam entri.
        $first = $detail['items'][0];
        $this->assertSame(['start' => '17:00', 'end' => '19:00', 'duration_minutes' => 120], $first['requested']);
        $this->assertSame($first['requested'], $first['approved']);
        $this->assertNull($first['approved_by']);
        $this->assertNull($first['supervisor']);
        $this->assertFalse($first['is_adjusted']);
        $this->assertSame(['count' => 0, 'minutes' => 0], $detail['pending']);

        $this->getJson('/api/v1/overtime-recap?'.self::RANGE)
            ->assertOk()
            ->assertJsonPath('data.meta.totals.total_cost', $this->payrollTotal('2026-10', 'overtime_pay'))
            ->assertJsonPath('data.items.0.employee.name', 'Ani')
            ->assertJsonPath('data.items.0.payroll_status', 'included');
        $this->getJson('/api/v1/overtime-recap/summary?'.self::RANGE)
            ->assertOk()
            ->assertJsonPath('data.total_cost', $this->payrollTotal('2026-10', 'overtime_pay'))
            ->assertJsonPath('data.overtime_count', 3);

        // Rentang sebagian bulan: rupiah per baris tidak berubah.
        $this->getJson("/api/v1/overtime-recap/{$this->ani->id}?date_from=2026-10-10&date_to=2026-10-31")
            ->assertOk()
            ->assertJsonPath('data.summary.total_cost', $payroll['dw_overtime_pay']);

        foreach (['xlsx', 'pdf'] as $format) {
            $this->get('/api/v1/overtime-recap/export?'.self::RANGE."&format={$format}&layout=per_date")->assertOk();
            $this->get("/api/v1/overtime-recap/{$this->ani->id}/export?".self::RANGE."&format={$format}")->assertOk();
        }
    }

    public function test_locked_month_follows_payroll_snapshot(): void
    {
        $this->postJson('/api/v1/payroll/lock', ['period' => '2026-10'])->assertOk();
        $snapshot = $this->payrollRow($this->ani->id);

        // Skema baru (gaji pokok naik) sesudah dikunci: Daftar Upah tetap potret, rekap ikut potret.
        $scheme = EmployeeWageScheme::query()->where('employee_id', $this->ani->id)->first();
        EmployeeWageScheme::query()->create([
            ...collect($scheme->getAttributes())->except(['id', 'created_at', 'updated_at'])->all(),
            'base_salary' => $scheme->base_salary * 2,
            'effective_date' => '2026-10-01',
        ]);

        $this->assertSame($snapshot['overtime_pay'], $this->payrollRow($this->ani->id)['overtime_pay']);
        $this->getJson("/api/v1/overtime-recap/{$this->ani->id}?".self::RANGE)
            ->assertOk()
            ->assertJsonPath('data.summary.total_cost', $snapshot['overtime_pay'])
            ->assertJsonPath('data.items.2.cost', $snapshot['dw_overtime_pay']);
        $this->getJson('/api/v1/overtime-recap?'.self::RANGE)->assertJsonPath('data.items.0.payroll_status', 'locked');
    }

    /** @return array<string, mixed> baris Daftar Upah Oktober 2026 satu karyawan */
    private function payrollRow(string $employeeId): array
    {
        return collect($this->getJson('/api/v1/payroll?period=2026-10')->assertOk()->json('data.rows'))->firstWhere('employee_id', $employeeId);
    }
}
