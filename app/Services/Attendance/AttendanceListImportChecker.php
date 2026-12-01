<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\EmployeeCategory;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Support\SubUnitAccess;
use Illuminate\Support\Carbon;

/**
 * MEMERIKSA file DAFTAR HADIR (tanpa menyimpan). Hasilnya per baris: status "benar" / "peringatan" / "salah",
 * errors, warnings, replacements; ditambah RENCANA perubahan per tanggal yang dipakai AttendanceImportService.
 *
 *   SALAH       No. Registrasi tidak ada / bukan Casual-DW / kategori lain (unggah di tab kategorinya) / tidak aktif
 *               dalam periode; kode di luar daftar; kode DW untuk Daily Worker; kode pada tanggal ketika karyawan tidak
 *               aktif; baris kembar (karyawan sama)
 *   PERINGATAN  jumlah K melebihi batas hari skema upah; karyawan aktif yang tidak ada di file
 *               (data unggahannya ikut dikosongkan)
 *
 * PENGGANTIAN (replacements, bukan peringatan): untuk karyawan yang ADA di file, isi file (kode, atau kosong) MENGGANTI
 * data sumber apa pun (finger print, mobile, atasan, manual). Tanggal yang kodenya berbeda dan bersumber selain
 * import_excel dilaporkan sebagai penggantian; data lama disimpan sebagai referensi saat disimpan. Kode sama = tidak
 * berubah (sumber tetap). Excel lama -> Excel baru bukan penggantian.
 *
 * Admin Sub Unit (lihat OutsideSubUnit): baris karyawan sub unit lain berstatus "salah" tetapi TIDAK menggagalkan
 * unggahan (baris lain tetap disimpan); kode pada tanggal di luar masa tugas di sub unitnya diabaikan; karyawan yang
 * tidak ada di file hanya dikosongkan pada tanggal milik sub unitnya.
 *
 * Mengunggah ulang MENGGANTIKAN data bersumber import_excel milik karyawan KATEGORI ITU: tanggal yang kosong di file
 * (atau karyawan kategori itu yang tidak ada di file) dan tersimpan dari import_excel akan dikosongkan.
 * Daily Worker tidak punya batas hari kerja (lihat PeriodEmployee::capDays).
 */
class AttendanceListImportChecker
{
    public function __construct(private AttendanceEmployees $attendanceEmployees, private SubUnitAccess $access) {}

    /**
     * @param  list<array{row: int, employee_id: ?string, registration_number: ?string, name: ?string, codes: array<string, ?string>}>  $fileRows
     * @return array{rows: list<array>, summary: array<string, int>, changes: list<array{employee_id: string, date: string, code: ?string, action: string}>, replacements: int, unchanged: int}
     */
    public function check(AttendancePeriod $period, EmployeeCategory $category, array $fileRows): array
    {
        $employees = $this->attendanceEmployees->forPeriod($period, $category);
        $stored = $this->storedDays($period);
        $allEmployees = Employee::all(['id', 'registration_number', 'name', 'employment_status']);
        $byId = $allEmployees->keyBy('id');
        $byRegistration = $allEmployees->whereNotNull('registration_number')->keyBy('registration_number');
        $outsideSubUnit = OutsideSubUnit::checker($this->access, $period);

        $rows = [];
        $changes = [];
        $replacements = 0;
        $unchanged = 0;
        $seen = [];

        foreach ($fileRows as $fileRow) {
            $result = $this->emptyResult($fileRow['row'], $fileRow['registration_number'], $fileRow['name']);
            $employee = ($fileRow['employee_id'] !== null ? $byId->get($fileRow['employee_id']) : null)
                ?? ($fileRow['registration_number'] !== null ? $byRegistration->get($fileRow['registration_number']) : null);

            if ($employee === null) {
                $this->error($result, 'No. Registrasi', $fileRow['registration_number'] === null
                    ? 'No. Registrasi wajib diisi'
                    : "No. Registrasi {$fileRow['registration_number']} tidak ditemukan");
            } else {
                $result['employee_id'] = $employee->id;
                $result['registration_number'] = $employee->registration_number;
                $result['name'] = $employee->name;

                $employeeCategory = EmployeeCategory::of($employee);
                if ($employeeCategory === null || ! $employeeCategory->isDailyWage()) {
                    $this->error($result, 'No. Registrasi', 'Bukan karyawan Casual / Daily Worker');
                } elseif ($employeeCategory !== $category) {
                    $this->error($result, 'No. Registrasi', $employeeCategory->wrongTabMessage());
                } elseif ($outsideSubUnit($employee->id)) {
                    OutsideSubUnit::reject($result);
                } elseif (! $employees->has($employee->id)) {
                    $this->error($result, 'No. Registrasi', 'Karyawan tidak aktif dalam periode '.$period->label());
                } elseif (isset($seen[$employee->id])) {
                    $this->error($result, 'No. Registrasi', "Baris kembar: karyawan ini sudah ada di baris {$seen[$employee->id]}");
                } else {
                    $seen[$employee->id] = $fileRow['row'];
                }
            }

            $item = $result['errors'] === [] ? $employees->get($employee->id) : null;
            $codes = $this->checkCodes($result, $fileRow['codes'], $item, $category);
            if ($item !== null) {
                $codes = $this->dropInaccessibleDates($result, $codes, $item);
            }

            if ($result['errors'] === [] && $item !== null) {
                $capDays = $item->capDays();
                $workDays = count(array_keys($codes, AttendanceCode::Work->value, true));
                if ($capDays !== null && $workDays > $capDays) {
                    $this->warning($result, 'K', "Jumlah K ({$workDays}) melebihi batas {$capDays} hari pada skema upah");
                }
                $unchanged += $this->plan($result, $item->employee->id, $codes, $stored[$item->employee->id] ?? [], $changes, $replacements);
            }

            $rows[] = $this->finish($result);
        }

        // Karyawan aktif yang tidak ada di file: peringatan, dan data unggahannya ikut dikosongkan.
        foreach ($employees as $id => $item) {
            if (isset($seen[$id])) {
                continue;
            }
            $result = $this->emptyResult(null, $item->employee->registration_number, $item->employee->name);
            $result['employee_id'] = $id;
            $this->warning($result, 'No. Registrasi', 'Karyawan aktif ini tidak ada di file; data hasil unggahan sebelumnya akan dikosongkan');
            foreach ($stored[$id] ?? [] as $date => $day) {
                if ($day['source'] === AttendanceSource::ImportExcel->value && $item->canAccessOn($date)) {
                    $changes[] = ['employee_id' => $id, 'date' => $date, 'code' => null, 'action' => 'delete'];
                }
            }
            $rows[] = $this->finish($result);
        }

        return [
            'rows' => $rows,
            'summary' => [
                'total_rows' => count($fileRows),
                'invalid' => count(array_filter($rows, fn (array $row) => $row['status'] === 'salah')),
                'warnings' => count(array_filter($rows, fn (array $row) => $row['warnings'] !== [])),
                'replacements' => $replacements,
                'will_create' => count(array_filter($changes, fn (array $change) => $change['action'] === 'create')),
                'will_update' => count(array_filter($changes, fn (array $change) => $change['action'] === 'update')),
                'will_delete' => count(array_filter($changes, fn (array $change) => $change['code'] === null)),
                'unchanged' => $unchanged,
            ],
            'changes' => $changes,
            'replacements' => $replacements,
            'unchanged' => $unchanged,
        ];
    }

    /**
     * Periksa kode per tanggal; hasilnya kode yang sudah dirapikan (huruf besar, kosong = null).
     *
     * @param  array<string, ?string>  $rawCodes
     * @return array<string, ?string>
     */
    private function checkCodes(array &$result, array $rawCodes, ?PeriodEmployee $item, EmployeeCategory $category): array
    {
        $codes = [];
        foreach ($rawCodes as $date => $raw) {
            $code = $raw === null ? null : mb_strtoupper(trim($raw));
            $codes[$date] = $code;
            if ($code === null) {
                continue;
            }

            $day = Carbon::parse($date)->day;
            if (AttendanceCode::tryFrom($code) === null) {
                $this->error($result, "Tgl {$day}", "Kode \"{$raw}\" tidak dikenal (pakai K, DW, I, S, M, C, atau L)");
            } elseif ($code === AttendanceCode::DailyWorker->value && ! $category->allowsDw()) {
                $this->error($result, "Tgl {$day}", EmployeeCategory::DW_CODE_ONLY_CASUAL_MESSAGE);
            } elseif ($item !== null && ! $item->isActiveOn($date)) {
                $this->error($result, "Tgl {$day}", "Karyawan tidak aktif pada tanggal {$day}");
            }
        }

        return $codes;
    }

    /**
     * Admin Sub Unit: kode pada tanggal ketika karyawan TIDAK bertugas di sub unitnya diabaikan (data sub unit lain
     * tidak disentuh), dengan peringatan. Hasilnya kode tanggal yang boleh diakses saja.
     *
     * @param  array<string, ?string>  $codes
     * @return array<string, ?string>
     */
    private function dropInaccessibleDates(array &$result, array $codes, PeriodEmployee $item): array
    {
        $ignoredDays = [];
        foreach ($codes as $date => $code) {
            if (! $item->canAccessOn($date)) {
                if ($code !== null) {
                    $ignoredDays[] = Carbon::parse($date)->day;
                }
                unset($codes[$date]);
            }
        }
        if ($ignoredDays !== []) {
            $this->warning($result, 'Tgl '.$ignoredDays[0], 'Kode tanggal '.implode(', ', $ignoredDays).' diabaikan: karyawan tidak bertugas di sub unit Anda pada tanggal itu');
        }

        return $codes;
    }

    /**
     * Bandingkan file dengan yang tersimpan, isi rencana perubahan & penggantian. Hasilnya jumlah tanggal yang tidak berubah.
     *
     * @param  array<string, ?string>  $codes
     * @param  array<string, array{code: string, source: string}>  $stored
     */
    private function plan(array &$result, string $employeeId, array $codes, array $stored, array &$changes, int &$replacements): int
    {
        $unchanged = 0;
        foreach ($codes as $date => $code) {
            $current = $stored[$date] ?? null;

            if ($current === null && $code === null) {
                continue;
            }
            if ($current !== null && $current['code'] === $code) {
                $unchanged++;

                continue;
            }
            if ($current !== null && $current['source'] !== AttendanceSource::ImportExcel->value) {
                $result['replacements'][] = ['date' => $date, 'current_source' => $current['source'], 'current_value' => $current['code'], 'file_value' => $code];
                $replacements++;
            }

            $changes[] = [
                'employee_id' => $employeeId,
                'date' => $date,
                'code' => $code,
                'action' => $code === null ? 'delete' : ($current === null ? 'create' : 'update'),
            ];
        }

        return $unchanged;
    }

    /** @return array<string, array<string, array{code: string, source: string}>> [id karyawan][tanggal] */
    private function storedDays(AttendancePeriod $period): array
    {
        $stored = [];
        AttendanceDay::query()
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get(['employee_id', 'date', 'status_code', 'source'])
            ->each(function (AttendanceDay $day) use (&$stored) {
                $stored[$day->employee_id][$day->date->toDateString()] = ['code' => $day->status_code->value, 'source' => $day->source->value];
            });

        return $stored;
    }

    private function emptyResult(?int $row, ?string $registrationNumber, ?string $name): array
    {
        return [
            'row' => $row, 'employee_id' => null, 'registration_number' => $registrationNumber, 'name' => $name,
            'status' => 'benar', 'errors' => [], 'warnings' => [], 'replacements' => [], 'outside_sub_unit' => false,
        ];
    }

    private function error(array &$result, string $column, string $message): void
    {
        $result['errors'][] = ['column' => $column, 'message' => $message];
    }

    private function warning(array &$result, string $column, string $message): void
    {
        $result['warnings'][] = ['column' => $column, 'message' => $message];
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
