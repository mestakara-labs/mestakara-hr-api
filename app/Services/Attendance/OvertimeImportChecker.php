<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceImportType;
use App\Enums\EmployeeCategory;
use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Support\ExcelValue;
use App\Support\SubUnitAccess;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * MEMERIKSA file LEMBUR REGULER / LEMBUR DW (tanpa menyimpan). Per baris lembur:
 *
 *   SALAH       No. Registrasi (Tetap & PKWT: NIK) kosong / tidak ditemukan / bukan Casual-DW-Tetap & PKWT / kategori lain (unggah di tab kategorinya; Lembur DW hanya
 *               untuk Casual) / tidak aktif pada tanggal itu; tanggal kosong / di luar
 *               periode; jam kosong / format salah; durasi 0; uraian kosong; tumpang tindih dengan baris lain karyawan
 *               & tanggal yang sama di file, atau dengan lembur tersimpan yang TETAP BERLAKU (jenis lain, atau jenis
 *               sama yang dipakai baris dilewati); tanggal berkode I/S/M/C
 *   PERINGATAN  total lembur (reguler + DW) melebihi batas per hari / per minggu; tanggal berkode L atau kosong
 *   DILEWATI    baris yang SAMA PERSIS (karyawan, tanggal, jam mulai & selesai) dengan lembur jenis sama dari manual /
 *               mobile yang tersimpan — template ikut memuat baris itu; data tersimpan tetap dipakai, baris file tidak
 *               disimpan. Status "peringatan", dihitung `unchanged`.
 *
 * Baris salah menolak seluruh unggahan.
 *
 * PENGGANTIAN (data terakhir berlaku, 1 Des 2026): untuk karyawan yang ADA di file, semua lembur jenis itu pada
 * periode itu dari manual / mobile (selain yang dipakai baris dilewati) DIGANTI baris file: tidak dihapus, ditandai
 * diganti (referensi) saat disimpan. Dilaporkan di rows[].replacements (baris karyawan itu pada tanggal yang sama,
 * atau baris pertamanya) &
 * summary.replacements. Karyawan yang tidak ada di file: lembur manual / mobile tetap berlaku.
 *
 * Mengunggah ulang MENGGANTIKAN semua lembur jenis itu bersumber import_excel pada periode itu (Lembur DW: juga yang
 * bersumber rekomendasi_sistem, lihat replacedSources()), untuk semua karyawan KATEGORI ITU termasuk yang tidak ada
 * di file (dihapus, will_delete). Lembur karyawan kategori lain tetap ada.
 */
class OvertimeImportChecker
{
    public function __construct(private AttendanceEmployees $attendanceEmployees, private SubUnitAccess $access) {}

    /**
     * @param  list<array{row: int, registration_number: ?string, nik: ?string, date: mixed, start_time: mixed, end_time: mixed, description: ?string}>  $fileRows
     * @return array{rows: list<array>, summary: array<string, int>, entries: list<array>, replaced_entry_ids: list<string>, replacements: int, deleted: int}
     */
    public function check(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, array $fileRows): array
    {
        $overtimeType = self::overtimeType($type);
        $employees = $this->attendanceEmployees->forPeriod($period, $category);
        // Kunci pencocokan: No. Registrasi; template Tetap & PKWT memakai NIK.
        $keyColumn = OvertimeLayout::usesNik($category) ? 'nik' : 'registration_number';
        $byKey = Employee::query()->whereNotNull($keyColumn)->get(['id', 'nik', 'registration_number', 'name', 'employment_status'])->keyBy($keyColumn);
        $codes = $this->storedCodes($period);
        $canAccess = $this->attendanceEmployees->accessChecker($period);
        [$stored, $deleted] = $this->storedEntries($period, $overtimeType, $category, $canAccess);
        $outsideSubUnit = OutsideSubUnit::checker($this->access, $period);

        // 1. Periksa isi setiap baris.
        $rows = [];
        $parsed = [];   // index baris => lembur yang terbaca
        foreach ($fileRows as $index => $fileRow) {
            $result = [
                'row' => $fileRow['row'], 'employee_id' => null, 'registration_number' => $fileRow['registration_number'], 'nik' => $fileRow['nik'] ?? null, 'name' => null,
                'status' => 'benar', 'errors' => [], 'warnings' => [], 'replacements' => [], 'outside_sub_unit' => false,
            ];
            $entry = $this->parseRow($result, $fileRow, $period, $overtimeType, $category, $employees, $byKey, $keyColumn, $outsideSubUnit);
            if ($entry !== null) {
                $parsed[$index] = $entry;
            }
            $rows[$index] = $result;
        }

        // 2. Baris yang sama persis dengan lembur manual / mobile tersimpan: dilewati, lembur tersimpan tetap berlaku.
        $skipped = [];      // index baris
        $matchedIds = [];   // id lembur tersimpan yang dipakai baris dilewati
        foreach ($parsed as $index => $entry) {
            foreach ($stored[$entry['employee_id']] ?? [] as $candidate) {
                if ($candidate['date'] === $entry['date'] && self::isSameStoredEntry($entry, $candidate, $overtimeType)) {
                    $skipped[$index] = true;
                    $matchedIds[$candidate['id']] = true;
                    $this->add($rows[$index], 'warnings', 'Jam Mulai', 'Sama dengan '.self::typeLabel($candidate['overtime_type'])." {$candidate['source']} tersimpan; baris ini dilewati (data tersimpan tetap dipakai)");

                    break;
                }
            }
        }

        // 3. Lembur manual / mobile jenis ini milik karyawan di file yang DIGANTI (selain yang dipakai baris dilewati).
        // Penggantian dilaporkan di baris karyawan itu pada tanggal yang sama; kalau tidak ada, baris pertamanya.
        $firstRowOf = [];
        $rowOnDate = [];
        foreach ($parsed as $index => $entry) {
            $firstRowOf[$entry['employee_id']] ??= $index;
            $rowOnDate[$entry['employee_id']][$entry['date']] ??= $index;
        }
        $kept = [];
        $replacedIds = [];
        foreach ($stored as $employeeId => $entries) {
            foreach ($entries as $candidate) {
                $isReplaced = isset($firstRowOf[$employeeId])
                    && ! isset($matchedIds[$candidate['id']])
                    && $candidate['overtime_type'] === $overtimeType->value
                    && in_array($candidate['source'], [OvertimeSource::Manual->value, OvertimeSource::Mobile->value], true)
                    && $period->contains($candidate['date'])
                    && $canAccess($employeeId, $candidate['date']);
                if (! $isReplaced) {
                    $kept[$employeeId][] = $candidate;

                    continue;
                }
                $replacedIds[] = $candidate['id'];
                $rows[$rowOnDate[$employeeId][$candidate['date']] ?? $firstRowOf[$employeeId]]['replacements'][] = [
                    'date' => $candidate['date'],
                    'current_source' => $candidate['source'],
                    'current_value' => OvertimeRules::label($candidate),
                    'file_value' => null,
                ];
            }
        }

        // 4. Tumpang tindih & kode daftar hadir.
        foreach ($parsed as $index => $entry) {
            foreach ($parsed as $otherIndex => $other) {
                if ($otherIndex < $index && $other['employee_id'] === $entry['employee_id'] && $other['date'] === $entry['date'] && OvertimeRules::overlaps($entry, $other)) {
                    $this->add($rows[$index], 'errors', 'Jam Mulai', "Tumpang tindih dengan baris {$fileRows[$otherIndex]['row']} (".OvertimeRules::label($other).')');
                }
            }

            if (! isset($skipped[$index])) {
                foreach ($kept[$entry['employee_id']] ?? [] as $other) {
                    if ($other['date'] !== $entry['date'] || ! OvertimeRules::overlaps($entry, $other)) {
                        continue;
                    }
                    $what = $other['overtime_type'] !== $overtimeType->value
                        ? self::typeLabel($other['overtime_type'])
                        : self::typeLabel($other['overtime_type']).' '.$other['source'];
                    $this->add($rows[$index], 'errors', 'Jam Mulai', "Tumpang tindih dengan {$what} tersimpan (".OvertimeRules::label($other).')');
                }
            }

            $code = $codes[$entry['employee_id']][$entry['date']] ?? null;
            if ($error = OvertimeRules::dayCodeError($code)) {
                $this->add($rows[$index], 'errors', 'Tanggal', $error);
            } elseif ($warning = OvertimeRules::dayCodeWarning($code, $category->isDailyWage())) {
                $this->add($rows[$index], 'warnings', 'Tanggal', $warning);
            }
        }

        // 5. Batas jam per hari / minggu dari baris yang akan disimpan + lembur tersimpan yang tetap berlaku.
        $rules = OvertimeRules::make();
        $toSave = array_filter($parsed, fn (array $entry, int $index) => $rows[$index]['errors'] === [] && ! isset($skipped[$index]), ARRAY_FILTER_USE_BOTH);
        $perEmployee = [];
        foreach ([...array_values($toSave), ...array_merge([], ...array_values($kept))] as $entry) {
            $perEmployee[$entry['employee_id']][] = $entry;
        }
        foreach ($toSave as $index => $entry) {
            foreach ($rules->limitWarnings($perEmployee[$entry['employee_id']], $entry['date']) as $warning) {
                $this->add($rows[$index], 'warnings', 'Durasi', $warning);
            }
        }

        $rows = array_map(fn (array $row) => $this->finish($row), array_values($rows));

        return [
            'rows' => $rows,
            'summary' => [
                'total_rows' => count($fileRows),
                'invalid' => count(array_filter($rows, fn (array $row) => $row['status'] === 'salah')),
                'warnings' => count(array_filter($rows, fn (array $row) => $row['warnings'] !== [])),
                'replacements' => count($replacedIds),
                'will_create' => count($toSave),
                'will_update' => 0,
                'will_delete' => $deleted,
                'unchanged' => count(array_filter(array_keys($skipped), fn (int $index) => $rows[$index]['status'] !== 'salah')),
            ],
            'entries' => array_values($toSave),
            'replaced_entry_ids' => $replacedIds,
            'replacements' => count($replacedIds),
            'deleted' => $deleted,
        ];
    }

    public static function overtimeType(AttendanceImportType $type): OvertimeType
    {
        return $type === AttendanceImportType::DailyWorkerOvertime ? OvertimeType::DailyWorker : OvertimeType::Regular;
    }

    /**
     * Sumber lembur jenis itu yang DIGANTI seluruhnya oleh unggahan Excel pada periode itu:
     * Lembur Reguler = import_excel; Lembur DW = import_excel & rekomendasi_sistem (saling menggantikan).
     * Manual & mobile tidak pernah dihapus.
     *
     * @return list<OvertimeSource>
     */
    public static function replacedSources(OvertimeType $type): array
    {
        return $type === OvertimeType::DailyWorker ? DwPeriodData::REPLACEABLE_SOURCES : [OvertimeSource::ImportExcel];
    }

    /**
     * Baca & periksa satu baris; hasilnya lembur yang terbaca, atau null kalau isinya salah.
     *
     * @param  Collection<string, PeriodEmployee>  $employees
     * @param  Collection<string, Employee>  $byKey  karyawan per nilai kunci ($keyColumn: registration_number / nik)
     * @param  Closure(string): bool  $outsideSubUnit  lihat OutsideSubUnit::checker()
     */
    private function parseRow(array &$result, array $fileRow, AttendancePeriod $period, OvertimeType $overtimeType, EmployeeCategory $category, Collection $employees, Collection $byKey, string $keyColumn, Closure $outsideSubUnit): ?array
    {
        $employee = null;
        $label = OvertimeLayout::keyLabel($category);
        $employeeKey = $fileRow[$keyColumn] ?? null;
        if ($employeeKey === null) {
            $this->add($result, 'errors', $label, "{$label} wajib diisi");
        } elseif (($found = $byKey->get($employeeKey)) === null) {
            $this->add($result, 'errors', $label, "{$label} {$employeeKey} tidak ditemukan");
        } else {
            $result['employee_id'] = $found->id;
            $result['name'] = $found->name;
            $result['registration_number'] = $found->registration_number;
            $result['nik'] = $found->nik;
            $foundCategory = EmployeeCategory::of($found);
            if ($foundCategory === null) {
                $this->add($result, 'errors', $label, 'Bukan karyawan Casual, Daily Worker, atau Tetap & PKWT');
            } elseif ($overtimeType === OvertimeType::DailyWorker && ! $foundCategory->allowsDw()) {
                $this->add($result, 'errors', $label, EmployeeCategory::DW_ONLY_CASUAL_MESSAGE);
            } elseif ($foundCategory !== $category) {
                $this->add($result, 'errors', $label, $foundCategory->wrongTabMessage());
            } elseif ($outsideSubUnit($found->id)) {
                OutsideSubUnit::reject($result, $label);
            } elseif (! $employees->has($found->id)) {
                $this->add($result, 'errors', $label, 'Karyawan tidak aktif dalam periode '.$period->label());
            } else {
                $employee = $employees->get($found->id);
            }
        }

        $date = ExcelValue::date($fileRow['date']);
        if ($date === null) {
            $this->add($result, 'errors', 'Tanggal', 'Tanggal wajib diisi');
        } elseif ($date === false) {
            $this->add($result, 'errors', 'Tanggal', 'Tanggal harus berformat DD/MM/YYYY');
        } elseif (! $period->contains($date)) {
            $this->add($result, 'errors', 'Tanggal', 'Tanggal di luar periode '.$period->label());
        } elseif ($employee !== null && ! $employee->isActiveOn($date->toDateString())) {
            $this->add($result, 'errors', 'Tanggal', 'Karyawan tidak aktif pada tanggal ini');
        } elseif ($employee !== null && ! $employee->canAccessOn($date->toDateString())) {
            // Admin Sub Unit: pada tanggal ini karyawan bertugas di sub unit lain.
            OutsideSubUnit::reject($result, $label);
        }

        $times = [];
        foreach (['start_time' => 'Jam Mulai', 'end_time' => 'Jam Selesai'] as $key => $label) {
            $times[$key] = ExcelValue::time($fileRow[$key]);
            if ($times[$key] === null) {
                $this->add($result, 'errors', $label, "{$label} wajib diisi");
            } elseif ($times[$key] === false) {
                $this->add($result, 'errors', $label, "{$label} harus berformat HH:MM, mis. 17:00");
            }
        }
        if (is_string($times['start_time']) && $times['start_time'] === $times['end_time']) {
            $this->add($result, 'errors', 'Durasi', 'Durasi lembur 0 (jam mulai sama dengan jam selesai)');
        }

        if ($fileRow['description'] === null) {
            $this->add($result, 'errors', 'Uraian Pekerjaan', 'Uraian Pekerjaan wajib diisi');
        }

        if ($result['errors'] !== []) {
            return null;
        }

        return [
            'employee_id' => $employee->employee->id,
            'date' => $date->toDateString(),
            'start_time' => $times['start_time'],
            'end_time' => $times['end_time'],
            'description' => $fileRow['description'],
        ];
    }

    /** @return array<string, array<string, string>> [id karyawan][tanggal] => kode daftar hadir tersimpan */
    private function storedCodes(AttendancePeriod $period): array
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

    /**
     * Lembur tersimpan (yang berlaku) di minggu-minggu yang menyentuh periode:
     *   stored   = yang TIDAK dihapus unggahan ini, per karyawan (check() memilah lagi mana yang diganti)
     *   deleted  = jumlah lembur jenis ini milik karyawan kategori itu dari sumber yang dihapus (replacedSources)
     *              di dalam periode
     *
     * Admin Sub Unit: hanya lembur yang boleh diakses ($canAccess) yang dihapus; sisanya tetap ada.
     *
     * @param  Closure(string, string): bool  $canAccess  lihat AttendanceEmployees::accessChecker()
     * @return array{0: array<string, list<array>>, 1: int}
     */
    private function storedEntries(AttendancePeriod $period, OvertimeType $type, EmployeeCategory $category, Closure $canAccess): array
    {
        [$from, $to] = OvertimeRules::weekBounds($period);
        $deletedSources = self::replacedSources($type);
        $categoryIds = Employee::query()->whereIn('employment_status', $category->employmentStatusValues())->pluck('id')->flip();
        $stored = [];
        $deleted = 0;

        OvertimeEntry::query()
            ->where('date', '>=', $from)
            ->where('date', '<', Carbon::parse($to)->addDay()->toDateString())
            ->orderBy('date')
            ->orderBy('start_time')
            ->get(['id', 'employee_id', 'date', 'start_time', 'end_time', 'overtime_type', 'source'])
            ->each(function (OvertimeEntry $entry) use (&$stored, &$deleted, $period, $type, $deletedSources, $categoryIds, $canAccess) {
                $isDeleted = $entry->overtime_type === $type
                    && in_array($entry->source, $deletedSources, true)
                    && $categoryIds->has($entry->employee_id)
                    && $period->contains($entry->date)
                    && $canAccess($entry->employee_id, $entry->date->toDateString());
                if ($isDeleted) {
                    $deleted++;

                    return;
                }
                $stored[$entry->employee_id][] = [
                    'id' => $entry->id,
                    'employee_id' => $entry->employee_id,
                    'date' => $entry->date->toDateString(),
                    'start_time' => substr($entry->start_time, 0, 5),
                    'end_time' => substr($entry->end_time, 0, 5),
                    'overtime_type' => $entry->overtime_type->value,
                    'source' => $entry->source->value,
                ];
            });

        return [$stored, $deleted];
    }

    /**
     * Baris file = lembur tersimpan jenis sama dari manual / mobile, jam persis sama? (baris dilewati)
     */
    private static function isSameStoredEntry(array $entry, array $stored, OvertimeType $type): bool
    {
        return $stored['overtime_type'] === $type->value
            && in_array($stored['source'], [OvertimeSource::Manual->value, OvertimeSource::Mobile->value], true)
            && $stored['start_time'] === $entry['start_time']
            && $stored['end_time'] === $entry['end_time'];
    }

    private static function typeLabel(string $overtimeType): string
    {
        return $overtimeType === OvertimeType::DailyWorker->value ? 'Lembur DW' : 'Lembur Reguler';
    }

    private function add(array &$result, string $list, string $column, string $message): void
    {
        $result[$list][] = ['column' => $column, 'message' => $message];
    }

    private function finish(array $result): array
    {
        $result['status'] = match (true) {
            $result['errors'] !== [] => 'salah',
            $result['warnings'] !== [] => 'peringatan',
            default => 'benar',
        };

        return $result;
    }
}
