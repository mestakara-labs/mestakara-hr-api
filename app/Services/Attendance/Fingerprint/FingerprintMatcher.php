<?php

namespace App\Services\Attendance\Fingerprint;

use App\Enums\AttendanceSource;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\FingerprintConversion;
use App\Models\FingerprintConversionScan;
use App\Models\MachineIdMapping;
use App\Services\Attendance\AttendanceEmployees;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\PeriodEmployee;
use App\Support\SubUnitAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * PENCOCOKAN ID mesin -> karyawan untuk satu konversi. Urutan per ID:
 *
 *   1. Pasangan tersimpan (machine_id_mappings) MENANG: diabaikan -> ignored; selain itu -> saved_mapping.
 *   2. ID = employees.registration_number PERSIS (trim saja, nol di depan tidak dibuang) -> auto_registration;
 *      nama di mesin bukan awalan nama karyawan (nama mesin terpotong ±15 huruf) -> name_mismatch (perlu konfirmasi).
 *   3. Selain itu -> unknown (perlu dipilihkan karyawan).
 *
 * Lalu dilewati bila: tanpa scan di rentang file (skipped_no_scan), karyawan di luar kategori konversi
 * (skipped_not_in_category), atau tidak aktif di periode / bukan karyawan dikelola akun / di luar sub unit konversi
 * (skipped_out_of_scope). Hanya auto_registration & saved_mapping yang masuk pratinjau & penerapan.
 */
class FingerprintMatcher
{
    public const AUTO_REGISTRATION = 'auto_registration';

    public const SAVED_MAPPING = 'saved_mapping';

    public const NAME_MISMATCH = 'name_mismatch';

    public const UNKNOWN = 'unknown';

    public const IGNORED = 'ignored';

    public const SKIPPED_NO_SCAN = 'skipped_no_scan';

    public const SKIPPED_NOT_IN_CATEGORY = 'skipped_not_in_category';

    public const SKIPPED_OUT_OF_SCOPE = 'skipped_out_of_scope';

    /** Hasil yang perlu tindak lanjut admin. */
    public const ACTION_RESULTS = [self::NAME_MISMATCH, self::UNKNOWN];

    /** Hasil yang ikut pratinjau & penerapan. */
    public const MATCHED_RESULTS = [self::AUTO_REGISTRATION, self::SAVED_MAPPING];

    private const EMPLOYEE_RELATIONS = ['assignments.position', 'assignments.subUnit'];

    public function __construct(private AttendanceEmployees $attendanceEmployees, private SubUnitAccess $access) {}

    public function match(FingerprintConversion $conversion): FingerprintMatchResult
    {
        $scanRows = $conversion->scans()->get();
        $machineIds = $scanRows->pluck('machine_id')->all();
        $period = new AttendancePeriod($conversion->period);
        $inScope = $this->inScope($conversion, $period);

        $mappings = MachineIdMapping::query()
            ->with(['employee' => fn ($query) => $query->with(self::EMPLOYEE_RELATIONS)])
            ->whereIn('machine_id', $machineIds)
            ->get()
            ->keyBy('machine_id');
        $byRegistration = Employee::query()
            ->with(self::EMPLOYEE_RELATIONS)
            ->whereIn('registration_number', $machineIds)
            ->get()
            ->keyBy('registration_number');
        $statuses = $conversion->employee_category->employmentStatusValues();

        $rows = [];
        $matched = [];
        foreach ($scanRows as $scanRow) {
            /** @var FingerprintConversionScan $scanRow */
            [$employee, $result] = $this->resolve($scanRow, $mappings->get($scanRow->machine_id), $byRegistration->get($scanRow->machine_id));
            $scanDays = count($scanRow->scans);

            if ($result !== self::IGNORED) {
                $result = match (true) {
                    $scanDays === 0 => self::SKIPPED_NO_SCAN,
                    $employee !== null && ! in_array($employee->employment_status, $statuses, true) => self::SKIPPED_NOT_IN_CATEGORY,
                    $employee !== null && ! $inScope->has($employee->id) => self::SKIPPED_OUT_OF_SCOPE,
                    default => $result,
                };
            }

            if (in_array($result, self::MATCHED_RESULTS, true)) {
                $this->addMatched($matched, $inScope->get($employee->id), $scanRow);
            }

            $rows[] = [
                'machine_id' => $scanRow->machine_id,
                'machine_name' => $scanRow->machine_name,
                // Karyawan di luar cakupan akun tidak ditampilkan identitasnya.
                'employee' => $employee !== null && $this->access->managesEmployee($employee->id)
                    ? $this->employeeSummary($employee, $inScope->get($employee->id), $period)
                    : null,
                'scan_days' => $scanDays,
                'result' => $result,
            ];
        }

        return new FingerprintMatchResult($rows, $this->summary($rows, $inScope, $matched, $conversion), $matched, $inScope);
    }

    /**
     * Karyawan kelompok konversi (Casual / Daily Worker / keduanya) yang aktif minimal sehari di periode & terlihat akun login. Konversi dengan sub unit:
     * hanya karyawan yang penempatannya di sub unit itu (Superadmin); Admin Sub Unit cukup dibatasi karyawan dikelola.
     *
     * @return Collection<string, PeriodEmployee>
     */
    public function inScope(FingerprintConversion $conversion, AttendancePeriod $period): Collection
    {
        $employees = $this->attendanceEmployees->forPeriod($period, $conversion->employee_category->category());

        if ($conversion->sub_unit_id !== null && ! $this->access->isLimited()) {
            $employees = $employees->filter(fn (PeriodEmployee $item) => ($item->subUnit()['id'] ?? null) === $conversion->sub_unit_id);
        }

        return $employees;
    }

    /**
     * Identitas karyawan untuk respons (MatchEmployee).
     *
     * @return array{id: string, name: string, registration_number: ?string, employment_status: ?string, sub_unit_name: ?string, position_name: ?string}
     */
    public function employeeSummary(Employee $employee, ?PeriodEmployee $periodEmployee = null, ?AttendancePeriod $period = null): array
    {
        $assignment = $periodEmployee?->assignment ?? $employee->mainAssignment($period?->referenceDate() ?? Carbon::today());

        return [
            'id' => $employee->id,
            'name' => $employee->name,
            'registration_number' => $employee->registration_number,
            'employment_status' => $employee->employment_status,
            'sub_unit_name' => $assignment?->subUnit?->name,
            'position_name' => $assignment?->position?->title,
        ];
    }

    /** Nama di mesin cocok dengan nama karyawan? Nama mesin terpotong ±15 huruf: cukup berupa awalan nama karyawan. */
    public static function namesMatch(?string $machineName, string $employeeName): bool
    {
        $machine = self::normalizeName($machineName ?? '');
        if ($machine === '') {
            return true;
        }
        $employee = self::normalizeName($employeeName);

        return str_starts_with($employee, $machine) || str_starts_with($machine, $employee);
    }

    /** Kemiripan nama 0–100: nama mesin dibandingkan dengan awalan nama karyawan sepanjang nama mesin. */
    public static function similarity(?string $machineName, string $employeeName): int
    {
        $machine = self::normalizeName($machineName ?? '');
        $employee = self::normalizeName($employeeName);
        if ($machine === '' || $employee === '') {
            return 0;
        }
        similar_text($machine, mb_substr($employee, 0, max(mb_strlen($machine), 1)), $percent);

        return (int) round($percent);
    }

    public static function normalizeName(string $name): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtoupper($name))));
    }

    /**
     * @return array{0: ?Employee, 1: string} karyawan & hasil sebelum dicek scan / kategori / jangkauan
     */
    private function resolve(FingerprintConversionScan $scanRow, ?MachineIdMapping $mapping, ?Employee $byRegistration): array
    {
        if ($mapping !== null) {
            return $mapping->employee_id === null ? [null, self::IGNORED] : [$mapping->employee, self::SAVED_MAPPING];
        }
        if ($byRegistration !== null) {
            return [$byRegistration, self::namesMatch($scanRow->machine_name, $byRegistration->name) ? self::AUTO_REGISTRATION : self::NAME_MISMATCH];
        }

        return [null, self::UNKNOWN];
    }

    /** @param  array<string, array{employee: PeriodEmployee, machine_ids: list<string>, scans: array<string, list<string>>}>  $matched */
    private function addMatched(array &$matched, PeriodEmployee $periodEmployee, FingerprintConversionScan $scanRow): void
    {
        $id = $periodEmployee->employee->id;
        $entry = $matched[$id] ?? ['employee' => $periodEmployee, 'machine_ids' => [], 'scans' => []];
        $entry['machine_ids'][] = $scanRow->machine_id;
        foreach ($scanRow->scans as $date => $times) {
            $merged = array_values(array_unique([...($entry['scans'][$date] ?? []), ...$times]));
            sort($merged);
            $entry['scans'][$date] = $merged;
        }
        ksort($entry['scans']);
        $matched[$id] = $entry;
    }

    /**
     * @param  list<array{result: string}>  $rows
     * @param  Collection<string, PeriodEmployee>  $inScope
     * @param  array<string, mixed>  $matched
     * @return array<string, mixed>
     */
    private function summary(array $rows, Collection $inScope, array $matched, FingerprintConversion $conversion): array
    {
        $counts = array_count_values(array_column($rows, 'result'));
        $count = fn (string $result) => $counts[$result] ?? 0;

        // Karyawan dalam cakupan tanpa ID mesin tercocokkan: punya absen mobile di rentang file, atau tanpa data.
        $withoutFingerprint = $inScope->keys()->diff(array_keys($matched));
        $withMobile = $withoutFingerprint->isEmpty() ? 0 : AttendanceDay::query()
            ->whereIn('employee_id', $withoutFingerprint->all())
            ->whereIn('source', [AttendanceSource::Mobile, AttendanceSource::Supervisor])
            ->where('date', '>=', $conversion->file_period_start->toDateString())
            ->where('date', '<', $conversion->file_period_end->copy()->addDay()->toDateString())
            ->distinct()
            ->count('employee_id');

        return [
            'auto_count' => $count(self::AUTO_REGISTRATION),
            'saved_mapping_count' => $count(self::SAVED_MAPPING),
            'name_mismatch_count' => $count(self::NAME_MISMATCH),
            'unknown_count' => $count(self::UNKNOWN),
            'ignored_count' => $count(self::IGNORED),
            'skipped_no_scan_count' => $count(self::SKIPPED_NO_SCAN),
            'skipped_not_in_category_count' => $count(self::SKIPPED_NOT_IN_CATEGORY),
            'skipped_out_of_scope_count' => $count(self::SKIPPED_OUT_OF_SCOPE),
            'without_fingerprint' => [
                'with_mobile' => $withMobile,
                'without_data' => $withoutFingerprint->count() - $withMobile,
            ],
        ];
    }
}
