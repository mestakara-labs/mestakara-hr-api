<?php

namespace App\Services\Attendance\Fingerprint;

use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Membuat file "Daftar Catatan" SINTETIS dengan tata letak sama seperti ekspor mesin finger print
 * (lihat FingerprintFileReader). Dipakai unduhan "Contoh File" dan fixture pengujian; ID & nama palsu.
 *
 *   FingerprintSampleWorkbook::build('2026-10-01', '2026-10-31', [
 *       ['machine_id' => '1218', 'machine_name' => 'YANTO ANGGARA', 'scans' => ['2026-10-02' => ['06:19', '14:13']]],
 *   ]);
 */
class FingerprintSampleWorkbook
{
    /** Hari singkat seperti di file mesin, Minggu = 0. */
    private const DAY_NAMES = ['Mgg', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];

    /**
     * @param  list<array{machine_id: string, machine_name?: ?string, scans?: array<string, list<string>>}>  $rows
     */
    public static function build(string $start, string $end, array $rows, ?string $printedAt = null): Spreadsheet
    {
        $from = Carbon::parse($start);
        $to = Carbon::parse($end);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet()->setTitle('Catatan');
        $sheet->setCellValue('A1', 'Daftar Catatan');
        $sheet->setCellValue('A2', 'Periode:');
        $sheet->setCellValue('C2', $from->format('d/m/Y').' ~ '.$to->format('d/m/Y'));
        $sheet->setCellValue('AB2', 'Dicetak:');
        $sheet->setCellValue('AE2', Carbon::parse($printedAt ?? $to->copy()->addDay())->format('d/m/Y'));
        $sheet->setCellValue('A3', 'No');
        $sheet->setCellValue('B3', 'Nama');

        $columns = [];
        $column = 3;
        for ($date = $from->copy(); $date->lessThanOrEqualTo($to); $date->addDay()) {
            $letter = Coordinate::stringFromColumnIndex($column++);
            $columns[$date->toDateString()] = $letter;
            $sheet->setCellValue($letter.'3', $date->day);
            $sheet->setCellValue($letter.'4', self::DAY_NAMES[$date->dayOfWeek]);
        }

        foreach (array_values($rows) as $index => $row) {
            $line = 5 + $index;
            $sheet->setCellValueExplicit('A'.$line, $row['machine_id'], DataType::TYPE_STRING);
            $sheet->setCellValue('B'.$line, $row['machine_name'] ?? null);
            foreach ($row['scans'] ?? [] as $date => $times) {
                if (isset($columns[$date]) && $times !== []) {
                    $sheet->setCellValue($columns[$date].$line, implode("\n", $times)."\n");
                }
            }
        }

        return $spreadsheet;
    }

    /** Contoh untuk unduhan "Contoh File": 3 ID palsu di bulan itu. */
    public static function sample(string $period): Spreadsheet
    {
        $start = Carbon::parse($period.'-01');
        $day = fn (int $day) => $start->copy()->setDay($day)->toDateString();

        return self::build($start->toDateString(), $start->copy()->endOfMonth()->toDateString(), [
            ['machine_id' => '101', 'machine_name' => 'CONTOH SATU', 'scans' => [$day(1) => ['06:55', '15:02'], $day(2) => ['07:01', '15:10']]],
            ['machine_id' => '102', 'machine_name' => 'CONTOH DUA', 'scans' => [$day(1) => ['13:58', '22:48'], $day(2) => ['14:03']]],
            ['machine_id' => '103', 'machine_name' => 'CONTOH TIGA', 'scans' => []],
        ]);
    }
}
