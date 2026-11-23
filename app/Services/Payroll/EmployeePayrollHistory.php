<?php

namespace App\Services\Payroll;

use App\Enums\PayrollPeriodStatus;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayslipReceipt;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Employee\EmployeeIdentity;
use App\Services\SelfService\PayslipService;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * RIWAYAT UPAH SATU KARYAWAN (desain v2 Bagian F): Detail Upah Karyawan & tab Histori Upah.
 *
 * Periode dikunci = potret Daftar Upah (payroll_snapshot_rows); periode belum dikunci = dihitung sekarang (PayrollData)
 * dan ditandai draft / is_estimate. Bulan tanpa baris Daftar Upah (karyawan tidak aktif / bukan Casual-DW) dilewati.
 * Angka upah hanya untuk pemilik upah.kelola: tanpa itu semua angka = null.
 */
class EmployeePayrollHistory
{
    /** Batas bulan per permintaan (bulan belum dikunci dihitung ulang, jadi dibatasi). */
    public const MAX_MONTHS = 24;

    /** @var array<string, PayrollData> */
    private array $loaded = [];

    public function __construct(private PayrollCalculator $calculator) {}

    /** @return array<string, mixed> */
    public function history(Employee $employee, string $monthFrom, string $monthTo, bool $withPay): array
    {
        $items = [];
        foreach ($this->months($monthFrom, $monthTo) as $period) {
            $row = $this->rowOf($employee, $period);
            if ($row === null) {
                continue;
            }
            $locked = $this->data($period)->locked;
            $items[] = [
                'period' => $period,
                'work_days' => (int) $row['hke'],
                'present_days' => (int) $row['present_days'],
                'gross_pay' => $withPay ? (int) $row['gross'] : null,
                'overtime_pay' => $withPay ? (int) $row['overtime_pay'] : null,
                'deductions' => $withPay ? (int) $row['deductions_total'] : null,
                'net_pay' => $withPay ? (int) $row['net'] : null,
                'status' => $locked ? 'locked' : 'draft',
                'payslip' => $this->payslip($employee->id, $period),
            ];
        }

        $sum = fn (string $key) => $withPay ? array_sum(array_column($items, $key)) : null;
        $latest = $this->latestRow($employee, $monthTo);

        return [
            'employee' => [
                ...EmployeeIdentity::of($employee, Carbon::createFromFormat('Y-m-d', "{$monthTo}-01")->endOfMonth()->min(LocalTime::today())),
                'wage_type' => $latest['wage_type'] ?? null,
                'payroll_group_name' => $latest['payroll_group_name'] ?? null,
                'cost_center_name' => $latest['cost_center_name'] ?? null,
                'bank' => ['name' => $latest['bank_name'] ?? null, 'account_masked' => PayslipService::maskAccount($latest['account_number'] ?? null)],
            ],
            'summary' => [
                'months' => count($items),
                'total_net_pay' => $sum('net_pay'),
                'average_net_pay' => $withPay && $items !== [] ? (int) round($sum('net_pay') / count($items)) : null,
                'total_overtime_pay' => $sum('overtime_pay'),
                'total_deductions' => $sum('deductions'),
            ],
            'items' => array_reverse($items),
        ];
    }

    /** @return array{year: int, months: list<array{period: string, net_pay: ?int, is_estimate: bool}>} */
    public function trend(Employee $employee, int $year, bool $withPay): array
    {
        $lastMonth = min("{$year}-12", LocalTime::today()->format('Y-m'));
        $months = [];
        foreach ($lastMonth < "{$year}-01" ? [] : $this->months("{$year}-01", $lastMonth) as $period) {
            $row = $this->rowOf($employee, $period);
            $months[] = [
                'period' => $period,
                'net_pay' => $row === null || ! $withPay ? null : (int) $row['net'],
                'is_estimate' => ! $this->data($period)->locked,
            ];
        }

        return ['year' => $year, 'months' => $months];
    }

    /**
     * Rincian satu periode. null = karyawan tidak ada di Daftar Upah periode itu.
     *
     * @return array<string, mixed>|null
     */
    public function period(Employee $employee, string $period, bool $withPay): ?array
    {
        $row = $this->rowOf($employee, $period);
        if ($row === null) {
            return null;
        }

        $amount = fn (mixed $value) => $withPay ? (int) $value : null;
        $earnings = array_values(array_filter([
            ['label' => 'Gaji Upah', 'amount' => $amount($row['base_pay'])],
            ['label' => 'Lembur Reguler', 'amount' => $amount($row['regular_overtime_pay'])],
            ['label' => 'Lembur DW', 'amount' => $amount($row['dw_overtime_pay'])],
            ['label' => 'Tunjangan Operasional & Jabatan', 'amount' => $amount($row['operational_allowance'])],
            ['label' => 'Insentif / Premi', 'amount' => $amount($row['incentive'])],
            ['label' => 'Uang Makan', 'amount' => $amount($row['meal_allowance'])],
        ], fn (array $line) => ! $withPay || $line['amount'] !== 0 || $line['label'] === 'Gaji Upah'));
        $deductions = array_values(array_filter([
            ['label' => 'BPJS TK/KES', 'amount' => $amount($row['bpjs'])],
            ['label' => 'PPh 21', 'amount' => $amount($row['pph21'])],
            ['label' => 'Kebun / Unit', 'amount' => $amount($row['unit'])],
        ], fn (array $line) => ! $withPay || $line['amount'] !== 0));

        return [
            'period' => $period,
            'status' => $this->data($period)->locked ? 'locked' : 'draft',
            'wage_info' => [
                'wage_type' => $row['wage_type'],
                'base_salary' => $amount($row['base_salary']),
                'daily_rate' => $amount($row['daily_rate']),
                'work_days' => (int) $row['hke'],
                'present_days' => (int) $row['present_days'],
            ],
            'earnings' => $earnings,
            'gross_pay' => $amount($row['gross']),
            'deductions' => $deductions,
            'total_deductions' => $amount($row['deductions_total']),
            'net_pay' => $amount($row['net']),
            'warnings' => $row['warnings'] ?? [],
            'payslip' => $this->payslip($employee->id, $period),
        ];
    }

    /** @return array<string, mixed>|null */
    private function rowOf(Employee $employee, string $period): ?array
    {
        return $this->data($period)->rows[$employee->id] ?? null;
    }

    /**
     * Data rekening, kelompok upah, dll.: dari baris bulan terakhir; isian kosong dilengkapi dari periode dikunci terakhir.
     *
     * @return array<string, mixed>|null
     */
    private function latestRow(Employee $employee, string $monthTo): ?array
    {
        $monthTo = min($monthTo, LocalTime::today()->format('Y-m'));
        $locked = PayrollPeriod::query()->where('period', '<=', $monthTo)->where('status', PayrollPeriodStatus::Locked)->orderByDesc('period')->value('period');
        $rows = array_values(array_filter(array_map(fn (?string $period) => $period === null ? null : $this->rowOf($employee, $period), [$monthTo, $locked])));
        if ($rows === []) {
            return null;
        }

        $merged = $rows[0];
        foreach ($rows[1] ?? [] as $key => $value) {
            $merged[$key] ??= $value;
        }

        return $merged;
    }

    private function data(string $period): PayrollData
    {
        return $this->loaded[$period] ??= PayrollData::load(new AttendancePeriod($period), $this->calculator);
    }

    /** @return array{status: string, published_at: ?string, opened_at: ?string, downloaded_at: ?string}|null */
    private function payslip(string $employeeId, string $period): ?array
    {
        $receipt = PayslipReceipt::query()->where('employee_id', $employeeId)->where('period', $period)->first();
        if ($receipt === null) {
            return null;
        }

        return [
            'status' => match (true) {
                $receipt->downloaded_at !== null => 'downloaded',
                $receipt->opened_at !== null => 'opened',
                default => 'published',
            },
            'published_at' => $receipt->published_at?->toIso8601String(),
            'opened_at' => $receipt->opened_at?->toIso8601String(),
            'downloaded_at' => $receipt->downloaded_at?->toIso8601String(),
        ];
    }

    /** @return list<string> YYYY-MM dari awal s.d. akhir (maks. MAX_MONTHS, tidak lewat bulan berjalan) */
    private function months(string $from, string $to): array
    {
        $to = min($to, LocalTime::today()->format('Y-m'));
        $months = [];
        for ($month = Carbon::createFromFormat('Y-m-d', "{$from}-01"); $month->format('Y-m') <= $to && count($months) < self::MAX_MONTHS; $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }
}
