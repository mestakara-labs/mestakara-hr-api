<?php

namespace App\Services\Attendance;

use App\Enums\EmployeeCategory;
use App\Enums\OvertimeType;
use App\Http\Resources\Auth\UserResource;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayReference;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * DATA BACA halaman Unggah Absensi:
 *
 *   summaries()      tab Daftar Hadir: per karyawan kategori itu jumlah kode, hari kosong, lembur, tanggal berreferensi
 *                    (replaced_count), peringatan
 *   overtimeList()   tab Lembur Reguler / Lembur DW: semua lembur jenis itu milik karyawan kategori itu + peringatannya
 *   employeeDetail() detail satu karyawan: setiap tanggal periode & lembur (data terakhir yang berlaku), ditambah
 *                    referensi: days[].references (isi hari yang diganti sumber lain) & replaced_overtime
 *
 * Admin Sub Unit: hanya karyawan & TANGGAL ketika karyawan bertugas di sub unitnya (PeriodEmployee::canAccessOn);
 * jumlah kode, hari kosong, dan lembur dihitung dari tanggal itu saja. Tanggal milik sub unit lain di detail
 * dikosongkan (is_accessible = false).
 */
class AttendanceOverview
{
    public function __construct(
        private AttendanceEmployees $attendanceEmployees,
        private AttendanceSummaryService $summaryService,
        private SubUnitAccess $access,
    ) {}

    /** @return list<array> */
    public function summaries(AttendancePeriod $period, EmployeeCategory $category): array
    {
        $employees = $this->attendanceEmployees->forPeriod($period, $category);
        $summary = $this->summaryService->forPeriod($period->period, $employees->keys());
        $codedDates = $this->codesByEmployee($period);
        $referenceDates = [];
        $this->referencesOf($period)->each(function (AttendanceDayReference $reference) use (&$referenceDates) {
            $referenceDates[$reference->employee_id][$reference->date->toDateString()] = true;
        });

        // Tetap & PKWT tidak punya daftar hadir: jumlah kode, hari tanpa kode, dan tanggal berreferensi selalu 0.
        $hasAttendanceList = $category->isDailyWage();

        return $employees->map(function (PeriodEmployee $item, string $id) use ($summary, $codedDates, $referenceDates, $hasAttendanceList) {
            $employeeSummary = $this->onlyAccessibleDates($summary[$id], $item, $codedDates[$id] ?? []);
            $codes = $hasAttendanceList ? $employeeSummary['codes'] : array_map(fn () => 0, $employeeSummary['codes']);
            $blankDays = $hasAttendanceList
                ? count(array_filter($item->activeDates(), fn (string $date) => $item->canAccessOn($date) && ! isset($codedDates[$id][$date])))
                : 0;
            // Jumlah tanggal periode yang punya referensi (data sumber lain yang diganti), hanya tanggal yang boleh diakses.
            $replacedCount = $hasAttendanceList
                ? count(array_filter(array_keys($referenceDates[$id] ?? []), fn (string $date) => $item->canAccessOn($date)))
                : 0;

            $warnings = [];
            if ($item->capDays() !== null && $codes['K'] > $item->capDays()) {
                $warnings[] = "K melebihi batas {$item->capDays()} hari";
            }
            if ($blankDays > 0) {
                $warnings[] = "{$blankDays} hari aktif tanpa kode";
            }

            return [
                ...$item->summary(),
                'sub_unit' => $item->subUnit(),
                'placement_object' => $item->placementObject(),
                ...$item->payrollIdentity(),
                'codes' => $codes,
                'blank_days' => $blankDays,
                'regular_overtime' => $this->overtimeTotals($employeeSummary['regular_overtime']),
                'dw_overtime' => $this->overtimeTotals($employeeSummary['dw_overtime']),
                'replaced_count' => $replacedCount,
                'warnings' => $warnings,
            ];
        })->values()->all();
    }

    /** @return list<array> */
    public function overtimeList(AttendancePeriod $period, OvertimeType $type, EmployeeCategory $category): array
    {
        $employees = $this->attendanceEmployees->forPeriod($period, $category);
        $statuses = $category->employmentStatusValues();
        $codes = $this->codesByEmployee($period);
        [$from, $to] = OvertimeRules::weekBounds($period);
        $all = OvertimeEntry::query()
            ->with(['employee:id,nik,registration_number,name,employment_status', 'updater.subUnit'])
            ->where('date', '>=', $from)
            ->where('date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->get();

        $perEmployee = [];
        foreach ($all as $entry) {
            $perEmployee[$entry->employee_id][] = $this->entryArray($entry);
        }

        $rules = OvertimeRules::make();
        $hasAttendanceList = $category->isDailyWage();

        return $all
            ->filter(fn (OvertimeEntry $entry) => $entry->overtime_type === $type && $period->contains($entry->date)
                && in_array($entry->employee->employment_status, $statuses, true)
                // Admin Sub Unit: hanya lembur karyawan sub unitnya pada tanggal bertugas di sana.
                && (! $this->access->isLimited() || ($employees->get($entry->employee_id)?->canAccessOn($entry->date->toDateString()) ?? false)))
            ->sortBy(fn (OvertimeEntry $entry) => [$entry->date->toDateString(), $entry->employee->name, $entry->start_time])
            ->map(function (OvertimeEntry $entry) use ($employees, $codes, $perEmployee, $rules, $hasAttendanceList) {
                $date = $entry->date->toDateString();
                $item = $employees->get($entry->employee_id);
                $code = $codes[$entry->employee_id][$date] ?? null;
                $warnings = $rules->limitWarnings($perEmployee[$entry->employee_id], $date);
                if ($message = OvertimeRules::dayCodeError($code) ?? OvertimeRules::dayCodeWarning($code, $hasAttendanceList)) {
                    $warnings[] = $message;
                }

                return [
                    'id' => $entry->id,
                    'date' => $date,
                    'start_time' => substr($entry->start_time, 0, 5),
                    'end_time' => substr($entry->end_time, 0, 5),
                    'duration_minutes' => $entry->duration_minutes,
                    'crosses_midnight' => OvertimeRules::crossesMidnight($entry->start_time, $entry->end_time),
                    'description' => $entry->description,
                    'source' => $entry->source->value,
                    'updated_by' => UserResource::updater($entry->updater),
                    'updated_at' => $entry->updated_at?->toIso8601String(),
                    'employee' => [
                        'id' => $entry->employee->id,
                        'registration_number' => $entry->employee->registration_number,
                        'nik' => $entry->employee->nik,
                        'name' => $entry->employee->name,
                        'employment_status' => $entry->employee->employment_status,
                    ],
                    'sub_unit' => $item?->subUnit(),
                    'placement_object' => $item?->placementObject(),
                    ...($item?->payrollIdentity() ?? ['position' => null, 'payroll_group' => null, 'cost_center' => null]),
                    'warnings' => $warnings,
                ];
            })
            ->values()
            ->all();
    }

    public function employeeDetail(Employee $employee, AttendancePeriod $period): array
    {
        $item = $this->attendanceEmployees->one($employee, $period);
        $days = AttendanceDay::query()
            ->with('updater.subUnit')
            ->where('employee_id', $employee->id)
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get()
            ->keyBy(fn (AttendanceDay $day) => $day->date->toDateString());

        $overtime = OvertimeEntry::withReplaced()
            ->with('updater.subUnit')
            ->where('employee_id', $employee->id)
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->filter(fn (OvertimeEntry $entry) => $item->canAccessOn($entry->date->toDateString()))
            ->partition(fn (OvertimeEntry $entry) => ! $entry->isReplaced());
        [$activeOvertime, $replacedOvertime] = $overtime;
        $references = $this->referencesOf($period, $employee->id)
            ->load('recorder.subUnit')
            ->groupBy(fn (AttendanceDayReference $reference) => $reference->date->toDateString());

        return [
            ...$item->summary(),
            'days' => array_map(function (string $date) use ($days, $item, $references) {
                // Tanggal milik sub unit lain (Admin Sub Unit) dikosongkan.
                $isAccessible = $item->canAccessOn($date);
                $day = $isAccessible ? $days->get($date) : null;

                return [
                    'date' => $date,
                    'status_code' => $day?->status_code->value,
                    'source' => $day?->source->value,
                    'is_active' => $item->isActiveOn($date),
                    'is_accessible' => $isAccessible,
                    'notes' => $day?->notes,
                    'updated_by' => UserResource::updater($day?->updater),
                    'updated_at' => $day?->updated_at?->toIso8601String(),
                    'references' => $isAccessible ? $this->dayReferences($references->get($date)) : [],
                ];
            }, $period->dates()),
            'overtime' => $activeOvertime->values()->map(fn (OvertimeEntry $entry) => $this->overtimeDetail($entry))->all(),
            // Lembur yang diganti lembur jenis sama dari sumber lain (referensi, tidak dihitung).
            'replaced_overtime' => $replacedOvertime->values()->map(fn (OvertimeEntry $entry) => [
                ...$this->overtimeDetail($entry),
                'replaced_at' => $entry->replaced_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Referensi satu tanggal, terbaru dulu.
     *
     * @param  EloquentCollection<int, AttendanceDayReference>|null  $references
     * @return list<array{source: string, status_code: string, recorded_by: ?array, recorded_at: ?string, replaced_at: string}>
     */
    private function dayReferences(?EloquentCollection $references): array
    {
        if ($references === null) {
            return [];
        }

        return $references->sortByDesc(fn (AttendanceDayReference $reference) => $reference->replaced_at->format('Y-m-d H:i:s.u').'|'.$reference->id)->values()->map(fn (AttendanceDayReference $reference) => [
            'source' => $reference->source->value,
            'status_code' => $reference->status_code->value,
            'recorded_by' => UserResource::updater($reference->recorder),
            'recorded_at' => $reference->recorded_at?->toIso8601String(),
            'replaced_at' => $reference->replaced_at->toIso8601String(),
        ])->all();
    }

    /** @return array<string, mixed> */
    private function overtimeDetail(OvertimeEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'date' => $entry->date->toDateString(),
            'start_time' => substr($entry->start_time, 0, 5),
            'end_time' => substr($entry->end_time, 0, 5),
            'duration_minutes' => $entry->duration_minutes,
            'overtime_type' => $entry->overtime_type->value,
            'description' => $entry->description,
            'source' => $entry->source->value,
            'updated_by' => UserResource::updater($entry->updater),
            'updated_at' => $entry->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Referensi hari absensi periode itu (semua karyawan, atau satu karyawan).
     *
     * @return EloquentCollection<int, AttendanceDayReference>
     */
    private function referencesOf(AttendancePeriod $period, ?string $employeeId = null): EloquentCollection
    {
        return AttendanceDayReference::query()
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get();
    }

    /**
     * Ringkasan absensi & lembur (AttendanceSummaryService) yang hanya menghitung tanggal yang boleh diakses akun login.
     * Admin SDM: tidak berubah.
     *
     * @param  array{codes: array<string, int>, regular_overtime: list<array>, dw_overtime: list<array>}  $summary
     * @param  array<string, string>  $codedDates  [tanggal => kode tersimpan]
     */
    private function onlyAccessibleDates(array $summary, PeriodEmployee $item, array $codedDates): array
    {
        if (! $item->hasLimitedDates()) {
            return $summary;
        }

        $codes = array_fill_keys(array_keys($summary['codes']), 0);
        foreach ($codedDates as $date => $code) {
            if ($item->canAccessOn($date) && isset($codes[$code])) {
                $codes[$code]++;
            }
        }
        $accessible = fn (array $entry) => $item->canAccessOn($entry['date']);

        return [
            ...$summary,
            'codes' => $codes,
            'regular_overtime' => array_values(array_filter($summary['regular_overtime'], $accessible)),
            'dw_overtime' => array_values(array_filter($summary['dw_overtime'], $accessible)),
        ];
    }

    /** @return array<string, array<string, string>> [id karyawan][tanggal] => kode tersimpan */
    private function codesByEmployee(AttendancePeriod $period): array
    {
        $codes = [];
        AttendanceDay::query()
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get(['employee_id', 'date', 'status_code'])
            ->each(function (AttendanceDay $day) use (&$codes) {
                $codes[$day->employee_id][$day->date->toDateString()] = $day->status_code->value;
            });

        return $codes;
    }

    /** @param  list<array{duration_minutes: int}>  $entries */
    private function overtimeTotals(array $entries): array
    {
        return ['entries' => count($entries), 'minutes' => array_sum(array_column($entries, 'duration_minutes'))];
    }

    private function entryArray(OvertimeEntry $entry): array
    {
        return [
            'employee_id' => $entry->employee_id,
            'date' => $entry->date->toDateString(),
            'start_time' => substr($entry->start_time, 0, 5),
            'end_time' => substr($entry->end_time, 0, 5),
        ];
    }
}
