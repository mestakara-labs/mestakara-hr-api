<?php

namespace App\Services\Attendance\Fingerprint;

use App\Enums\AttendanceSource;
use App\Enums\EmployeeCategory;
use App\Enums\FingerprintEmployeeGroup;
use App\Models\AttendanceDay;
use App\Models\FingerprintConversion;
use App\Models\Holiday;
use App\Services\Attendance\AttendanceListTemplateWorkbook;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\PeriodEmployee;
use Illuminate\Validation\ValidationException;

/**
 * EKSPOR hasil konversi = template Daftar Hadir (AttendanceListTemplateWorkbook) untuk periode & SATU kategori
 * (konversi kelompok "all" diekspor per kategori: Casual dan Daily Worker),
 * jadi bisa diunggah ulang lewat Unggah Absensi. Isinya Daftar Hadir SETELAH konversi diterapkan:
 * karyawan tercocokkan memakai kode pratinjau di rentang file; tanggal lain & karyawan lain memakai kode tersimpan.
 * Kode bersumber Unggah Daftar Hadir (import_excel) TIDAK ikut: tanggal tanpa data finger print dibiarkan kosong
 * (kecuali diisi mobile / atasan / manual).
 */
class FingerprintExport
{
    public function __construct(
        private FingerprintMatcher $matcher,
        private FingerprintPreview $preview,
        private AttendanceListTemplateWorkbook $workbook,
    ) {}

    /** @return array{path: string, file_name: string} file sementara (hapus setelah dikirim) */
    public function write(FingerprintConversion $conversion, ?EmployeeCategory $category = null): array
    {
        $category = $this->category($conversion->employee_category, $category);
        $period = new AttendancePeriod($conversion->period);
        $match = $this->matcher->match($conversion);
        $preview = $this->preview->build($conversion, $match);
        $statuses = $category->employmentStatusValues();
        $employees = $match->inScope->filter(fn (PeriodEmployee $item) => in_array($item->employee->employment_status, $statuses, true));

        $codes = [];
        AttendanceDay::query()
            ->whereIn('employee_id', $employees->keys()->all())
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->where('source', '!=', AttendanceSource::ImportExcel->value)
            ->get()
            ->each(function (AttendanceDay $day) use (&$codes, $employees) {
                $date = $day->date->toDateString();
                if ($employees->get($day->employee_id)->canAccessOn($date)) {
                    $codes[$day->employee_id][$date] = $day->status_code->value;
                }
            });
        foreach ($preview->rows as $employeeId => $row) {
            if (! $employees->has($employeeId)) {
                continue;
            }
            foreach ($row['cells'] as $cell) {
                if ($cell['code'] === null || $cell['source'] === AttendanceSource::ImportExcel->value) {
                    unset($codes[$employeeId][$cell['date']]);
                } else {
                    $codes[$employeeId][$cell['date']] = $cell['code'];
                }
            }
        }

        $holidays = Holiday::query()
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get()
            ->mapWithKeys(fn (Holiday $holiday) => [$holiday->date->toDateString() => $holiday->name])
            ->all();

        return [
            'path' => $this->workbook->write($period, $category, $employees, $codes, $holidays),
            'file_name' => 'Daftar Hadir Finger Print '.$category->label().' - '.$period->label().'.xlsx',
        ];
    }

    /** Kategori yang diekspor: wajib dipilih untuk kelompok all; selain itu harus sama dengan kelompok konversi. */
    private function category(FingerprintEmployeeGroup $group, ?EmployeeCategory $requested): EmployeeCategory
    {
        if ($group === FingerprintEmployeeGroup::All) {
            return $requested ?? throw ValidationException::withMessages([
                'employee_category' => 'Pilih kategori yang diekspor: Casual atau Daily Worker',
            ]);
        }
        if ($requested !== null && $requested !== $group->category()) {
            throw ValidationException::withMessages(['employee_category' => 'Kategori harus sama dengan kelompok konversi']);
        }

        return $group->category();
    }
}
