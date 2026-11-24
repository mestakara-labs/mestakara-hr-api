<?php

namespace App\Services\Payroll;

use App\Enums\OvertimeType;
use App\Enums\PayrollPeriodStatus;
use App\Enums\WageType;
use App\Models\Employee;
use App\Models\OvertimeEntry;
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
        $months = $this->months($monthFrom, $monthTo);
        $overtime = $months === [] ? [] : $this->overtimeMinutes($employee, $months[0], end($months));
        foreach ($months as $period) {
            $row = $this->rowOf($employee, $period);
            if ($row === null) {
                continue;
            }
            $locked = $this->data($period)->locked;
            $items[] = [
                'period' => $period,
                'work_days' => (int) $row['hke'],
                'present_days' => (int) $row['present_days'],
                'base_pay' => $withPay ? (int) $row['base_pay'] : null,
                'overtime_minutes' => array_sum($overtime[$period] ?? []),
                // Tunjangan = tunjangan operasional & jabatan + insentif / premi.
                'allowance' => $withPay ? (int) $row['operational_allowance'] + (int) $row['incentive'] : null,
                'meal_allowance' => $withPay ? (int) $row['meal_allowance'] : null,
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
                'base_salary' => $withPay && $latest !== null ? (int) $latest['base_salary'] : null,
                'daily_rate' => $withPay && $latest !== null ? (int) $latest['daily_rate'] : null,
                'work_days' => $latest === null ? null : (int) $latest['hke'],
                'payroll_group_name' => $latest['payroll_group_name'] ?? null,
                'cost_center_code' => $latest['cost_center_code'] ?? null,
                'cost_center_name' => $latest['cost_center_name'] ?? null,
                'bank' => $this->bank($latest),
            ],
            'summary' => [
                'months' => count($items),
                'total_net_pay' => $sum('net_pay'),
                'average_net_pay' => $withPay && $items !== [] ? (int) round($sum('net_pay') / count($items)) : null,
                'total_overtime_pay' => $sum('overtime_pay'),
                'total_deductions' => $sum('deductions'),
                'total_overtime_minutes' => array_sum(array_column($items, 'overtime_minutes')),
                'total_present_days' => array_sum(array_column($items, 'present_days')),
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
        $overtime = $this->overtimeMinutes($employee, $period, $period)[$period] ?? [];
        $presentDays = (int) $row['present_days'];
        $earnings = array_values(array_filter([
            ['label' => 'Gaji Upah', 'amount' => $amount($row['base_pay']), 'note' => $this->basePayNote($row, $withPay)],
            ['label' => 'Lembur Reguler', 'amount' => $amount($row['regular_overtime_pay']), 'note' => self::hoursNote($overtime[OvertimeType::Regular->value] ?? 0)],
            ['label' => 'Lembur DW', 'amount' => $amount($row['dw_overtime_pay']), 'note' => self::hoursNote($overtime[OvertimeType::DailyWorker->value] ?? 0)],
            ['label' => 'Tunjangan Operasional & Jabatan', 'amount' => $amount($row['operational_allowance']), 'note' => null],
            ['label' => 'Insentif / Premi', 'amount' => $amount($row['incentive']), 'note' => null],
            ['label' => 'Uang Makan', 'amount' => $amount($row['meal_allowance']), 'note' => $withPay && $presentDays > 0 && (int) $row['meal_allowance'] > 0
                ? "{$presentDays} hari K × ".self::rupiah(intdiv((int) $row['meal_allowance'], $presentDays))
                : ($presentDays > 0 && (int) $row['meal_allowance'] > 0 ? "{$presentDays} hari K" : null)],
        ], fn (array $line) => ! $withPay || $line['amount'] !== 0 || $line['label'] === 'Gaji Upah'));
        $deductions = array_values(array_filter([
            ['label' => 'BPJS TK/KES', 'amount' => $amount($row['bpjs']), 'note' => null],
            ['label' => 'PPh 21', 'amount' => $amount($row['pph21']), 'note' => null],
            ['label' => 'Kebun / Unit', 'amount' => $amount($row['unit']), 'note' => null],
        ], fn (array $line) => ! $withPay || $line['amount'] !== 0));
        $lock = PayrollPeriod::query()->where('period', $period)->where('status', PayrollPeriodStatus::Locked)->first();

        return [
            'period' => $period,
            'status' => $this->data($period)->locked ? 'locked' : 'draft',
            'locked_at' => $lock?->locked_at === null ? null : LocalTime::isoInstant($lock->locked_at),
            'payroll_group_name' => $row['payroll_group_name'] ?? null,
            'cost_center_code' => $row['cost_center_code'] ?? null,
            'bank' => $this->bank($row),
            'wage_info' => [
                'wage_type' => $row['wage_type'],
                'base_salary' => $amount($row['base_salary']),
                'daily_rate' => $amount($row['daily_rate']),
                'work_days' => (int) $row['hke'],
                'present_days' => $presentDays,
                'active_days' => (int) $row['active_days'],
                'calendar_days' => (int) $row['calendar_days'],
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

    /**
     * Tabel per bulan untuk ekspor (kolom sama dengan layar Detail Upah Karyawan).
     *
     * @return array{headers: list<string>, rows: list<list<string|int|null>>}
     */
    public function table(Employee $employee, string $monthFrom, string $monthTo): array
    {
        $history = $this->history($employee, $monthFrom, $monthTo, true);
        $rows = array_map(fn (array $item) => [
            (new AttendancePeriod($item['period']))->label(),
            $item['present_days'], $item['work_days'], $item['base_pay'], $item['overtime_pay'], round($item['overtime_minutes'] / 60, 1),
            $item['allowance'], $item['meal_allowance'], $item['gross_pay'], $item['deductions'], $item['net_pay'],
            $item['status'] === 'locked' ? 'Dikunci' : 'Draf',
        ], array_reverse($history['items']));
        $summary = $history['summary'];
        $total = fn (string $key) => array_sum(array_column($history['items'], $key));
        $rows[] = [
            'Total', $summary['total_present_days'], null, $total('base_pay'), $summary['total_overtime_pay'],
            round($summary['total_overtime_minutes'] / 60, 1), $total('allowance'), $total('meal_allowance'), $total('gross_pay'),
            $summary['total_deductions'], $summary['total_net_pay'], null,
        ];

        return [
            'headers' => ['Periode', 'K', 'HKE', 'Gaji Upah', 'Lembur', 'Lembur (jam)', 'Tunjangan', 'Uang Makan', 'Jumlah', 'Potongan', 'Diterima', 'Status'],
            'rows' => $rows,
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

    /**
     * Menit lembur tercatat per bulan per jenis (reguler / dw) dari tabel lembur.
     *
     * @return array<string, array<string, int>> [YYYY-MM => [jenis => menit]]
     */
    private function overtimeMinutes(Employee $employee, string $monthFrom, string $monthTo): array
    {
        $result = [];
        $entries = OvertimeEntry::query()->where('employee_id', $employee->id)
            ->whereDateBetween('date', "{$monthFrom}-01", Carbon::createFromFormat('Y-m-d', "{$monthTo}-01")->endOfMonth()->toDateString())
            ->get(['date', 'overtime_type', 'duration_minutes']);
        foreach ($entries as $entry) {
            $month = $entry->date->format('Y-m');
            $type = $entry->overtime_type->value;
            $result[$month][$type] = ($result[$month][$type] ?? 0) + (int) $entry->duration_minutes;
        }

        return $result;
    }

    /** Keterangan Gaji Upah: harian "24 hari × Rp95.000"; bulanan dipotong "aktif 20 dari 31 hari". */
    private function basePayNote(array $row, bool $withPay): ?string
    {
        if ($row['wage_type'] === WageType::Daily->value) {
            return $withPay ? "{$row['present_days']} hari × ".self::rupiah((int) $row['daily_rate']) : "{$row['present_days']} hari";
        }
        if ((int) $row['active_days'] < (int) $row['calendar_days']) {
            return "aktif {$row['active_days']} dari {$row['calendar_days']} hari";
        }

        return null;
    }

    private static function hoursNote(int $minutes): ?string
    {
        if ($minutes <= 0) {
            return null;
        }
        $hours = $minutes / 60;

        return (floor($hours) === $hours ? (int) $hours : str_replace('.', ',', (string) round($hours, 1))).' jam';
    }

    private static function rupiah(int $value): string
    {
        return 'Rp'.number_format($value, 0, ',', '.');
    }

    /** @return array{name: ?string, account_masked: ?string, account_holder: ?string} */
    private function bank(?array $row): array
    {
        return [
            'name' => $row['bank_name'] ?? null,
            'account_masked' => PayslipService::maskAccount($row['account_number'] ?? null),
            'account_holder' => $row['account_name'] ?? null,
        ];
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
