<?php

namespace App\Services\Dashboard;

use App\Enums\PayrollPeriodStatus;
use App\Models\PayrollPeriod;
use App\Services\Attendance\AttendanceEmployees;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\AttendanceSummaryService;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollData;
use App\Support\SubUnitAccess;

/**
 * ANGKA UPAH PER BULAN untuk dashboard & analitik — SUMBERNYA SAMA dengan Daftar Upah (PayrollData: periode dikunci
 * memakai potret, periode draf dihitung PayrollCalculator). Setiap baris dipasangkan dengan fakta karyawan pada
 * tanggal acuan bulan itu (untuk filter & dimensi selain bidang / kelompok / cost center, yang diambil dari baris).
 *
 * Satu bulan dihitung SEKALI per permintaan (memo); data karyawan dimuat sekali (PayrollCalculator yang sama).
 * Baris bulan disimpan di DashboardCache (antarpermintaan) dan dihitung ulang hanya bila data sumbernya berubah.
 * Satu instance per permintaan (lihat AppServiceProvider::onePerRequest()).
 */
class PayrollMonths
{
    /** Komponen upah: [kunci => [label, fungsi nilai dari baris datar Daftar Upah]]. */
    public const COMPONENTS = [
        'base_pay' => 'Gaji',
        'regular_overtime_pay' => 'Lembur Reguler',
        'dw_overtime_pay' => 'Lembur DW',
        'overtime_pay' => 'Lembur',
        'operational_allowance' => 'Ops & Jab',
        'incentive' => 'Insentif',
        'meal_allowance' => 'Uang Makan',
        'allowances' => 'Tunjangan',
        'deductions' => 'Potongan',
        'gross' => 'Jumlah Upah',
        'net' => 'Diterima',
    ];

    /** @var array<string, list<array{month: string, row: array<string, mixed>, facts: EmployeeFacts}>> */
    private array $rowsByMonth = [];

    private PayrollCalculator $calculator;

    /** @var array<string, true>|null bulan yang Daftar Upah-nya dikunci (dibaca sekali per permintaan) */
    private ?array $lockedMonths = null;

    public function __construct(
        AttendanceEmployees $attendanceEmployees,
        AttendanceSummaryService $summaryService,
        private WorkforceFacts $workforce,
        private SubUnitAccess $access,
        private DashboardCache $cache,
    ) {
        // Karyawan dimuat sekali (WorkforceFacts) dan dipakai untuk semua bulan dalam permintaan ini.
        $this->calculator = new PayrollCalculator($attendanceEmployees->useEmployees($workforce->employees()), $summaryService);
    }

    /**
     * Baris Daftar Upah satu bulan (Casual & DW yang aktif minimal satu hari), sudah disaring.
     *
     * @return list<array{month: string, row: array<string, mixed>, facts: EmployeeFacts}>
     */
    public function month(string $month, DashboardFilters $filters): array
    {
        if (! isset($this->rowsByMonth[$month])) {
            $period = new AttendancePeriod($month);
            $locked = $this->isLocked($month);
            $rows = $this->visibleRows($period, $this->cache->remember(
                'payroll', $month, $this->cacheScope(), $locked,
                fn () => PayrollData::rowsOnly($period, $locked, $this->calculator),
            ));
            $facts = $this->workforce->forEmployees($period->referenceDate(), array_keys($rows));
            $items = [];
            foreach ($rows as $employeeId => $row) {
                $items[] = ['month' => $month, 'row' => $row, 'facts' => $facts[$employeeId]];
            }
            $this->rowsByMonth[$month] = $items;
        }

        return array_values(array_filter(
            $this->rowsByMonth[$month],
            fn (array $item) => $filters->matches($item['facts'], $item['row']),
        ));
    }

    /** Daftar Upah bulan itu sudah dikunci? */
    public function isLocked(string $month): bool
    {
        $this->lockedMonths ??= PayrollPeriod::query()->where('status', PayrollPeriodStatus::Locked)->pluck('period')->flip()->map(fn () => true)->all();

        return isset($this->lockedMonths[$month]);
    }

    /** Kunci cakupan untuk DashboardCache: baris draf sudah disaring sub unit akun login. */
    public function cacheScope(): string
    {
        return $this->access->subUnitId ?? 'all';
    }

    /**
     * Admin Sub Unit: hanya baris karyawan yang punya penugasan di sub unitnya pada bulan itu (minimal satu hari).
     *
     * @param  array<string, array<string, mixed>>  $rows  dikunci id karyawan
     * @return array<string, array<string, mixed>>
     */
    private function visibleRows(AttendancePeriod $period, array $rows): array
    {
        $employees = $this->workforce->employees();

        return array_filter(
            $rows,
            fn (string $employeeId) => $employees->has($employeeId)
                && $this->access->seesLoadedEmployee($employees->get($employeeId), $period->start(), $period->end()),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Semua baris dalam rentang, urut bulan.
     *
     * @return list<array{month: string, row: array<string, mixed>, facts: EmployeeFacts}>
     */
    public function range(DashboardPeriod $period, DashboardFilters $filters): array
    {
        return array_merge(...array_map(fn (string $month) => $this->month($month, $filters), $period->months()) ?: [[]]);
    }

    /** Nilai satu komponen dari baris datar Daftar Upah (lihat COMPONENTS). */
    public static function value(array $row, string $component): int
    {
        return match ($component) {
            'allowances' => $row['operational_allowance'] + $row['incentive'] + $row['meal_allowance'],
            'deductions' => $row['deductions_total'],
            default => (int) $row[$component],
        };
    }

    /**
     * Jumlah komponen beberapa baris.
     *
     * @param  iterable<array{row: array<string, mixed>}>  $items
     */
    public static function sum(iterable $items, string $component): int
    {
        $total = 0;
        foreach ($items as $item) {
            $total += self::value($item['row'], $component);
        }

        return $total;
    }
}
