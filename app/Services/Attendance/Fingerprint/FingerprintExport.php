<?php

namespace App\Services\Attendance\Fingerprint;

use App\Models\AttendanceDay;
use App\Models\FingerprintConversion;
use App\Models\Holiday;
use App\Services\Attendance\AttendanceListTemplateWorkbook;
use App\Services\Attendance\AttendancePeriod;

/**
 * EKSPOR hasil konversi = template Daftar Hadir (AttendanceListTemplateWorkbook) untuk periode & kategori konversi,
 * jadi bisa diunggah ulang lewat Unggah Absensi. Isinya Daftar Hadir SETELAH konversi diterapkan:
 * karyawan tercocokkan memakai kode pratinjau di rentang file; tanggal lain & karyawan lain memakai kode tersimpan.
 */
class FingerprintExport
{
    public function __construct(
        private FingerprintMatcher $matcher,
        private FingerprintPreview $preview,
        private AttendanceListTemplateWorkbook $workbook,
    ) {}

    /** @return array{path: string, file_name: string} file sementara (hapus setelah dikirim) */
    public function write(FingerprintConversion $conversion): array
    {
        $period = new AttendancePeriod($conversion->period);
        $match = $this->matcher->match($conversion);
        $preview = $this->preview->build($conversion, $match);
        $employees = $match->inScope;

        $codes = [];
        AttendanceDay::query()
            ->whereIn('employee_id', $employees->keys()->all())
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get()
            ->each(function (AttendanceDay $day) use (&$codes, $employees) {
                $date = $day->date->toDateString();
                if ($employees->get($day->employee_id)->canAccessOn($date)) {
                    $codes[$day->employee_id][$date] = $day->status_code->value;
                }
            });
        foreach ($preview->rows as $employeeId => $row) {
            foreach ($row['cells'] as $cell) {
                if ($cell['code'] === null) {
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
            'path' => $this->workbook->write($period, $conversion->employee_category, $employees, $codes, $holidays),
            'file_name' => 'Daftar Hadir Finger Print '.$conversion->employee_category->label().' - '.$period->label().'.xlsx',
        ];
    }
}
