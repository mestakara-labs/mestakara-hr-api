<?php

namespace App\Services\Attendance\Fingerprint;

use App\Support\FingerprintConversionException;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Membaca file ekspor mesin finger print, laporan "Daftar Catatan" (1 sheet, mis. bernama "Catatan"):
 *
 *   A1  "Daftar Catatan"
 *   A2  "Periode:"   ... sel berisi "dd/mm/yyyy ~ dd/mm/yyyy" (mis. C2)   ... "Dicetak:" lalu "dd/mm/yyyy" (mis. AE2)
 *   A3  "No"   B3 "Nama"   C3.. nomor tanggal 1..31
 *   baris 4  nama hari (Rab, Kam, ...)
 *   baris 5+ satu ID mesin per baris: No = ID mesin, Nama (terpotong ±15 huruf), tiap sel tanggal 0..n jam "HH:MM"
 *            dipisah baris baru
 *
 * Format dicoba berurutan Xlsx -> Xls -> Html -> Csv (IOFactory::identify tidak dipakai: gagal pada sebagian path).
 * Rentang file boleh sebagian bulan; jam di tanggal di luar rentang diabaikan.
 * Bukan laporan ini / lebih dari 1 sheet -> FingerprintConversionException file_not_recognized.
 */
class FingerprintFileReader
{
    /** Urutan format yang dicoba. */
    private const READER_TYPES = ['Xlsx', 'Xls', 'Html', 'Csv'];

    private const FIRST_DATA_ROW = 5;

    private const MULTI_SHEET_MESSAGE = 'File berisi lebih dari 1 sheet. Unggah file ekspor "Daftar Catatan" apa adanya dari mesin (1 sheet).';

    /** dd/mm/yyyy (tanpa pembatas regex, supaya bisa digabung). */
    private const DATE = '(\d{1,2})/(\d{1,2})/(\d{4})';

    public function read(string $path): FingerprintFile
    {
        $spreadsheet = $this->open($path);

        try {
            if ($spreadsheet->getSheetCount() !== 1) {
                throw FingerprintConversionException::fileNotRecognized(self::MULTI_SHEET_MESSAGE);
            }

            return $this->parse($spreadsheet->getSheet(0));
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function open(string $path): Spreadsheet
    {
        foreach (self::READER_TYPES as $type) {
            try {
                $reader = IOFactory::createReader($type);
                if (! $reader->canRead($path)) {
                    continue;
                }
                // Jumlah sheet dicek sebelum memuat isi: workbook besar berisi banyak sheet tidak perlu dimuat.
                if (method_exists($reader, 'listWorksheetNames') && count($reader->listWorksheetNames($path)) !== 1) {
                    throw FingerprintConversionException::fileNotRecognized(self::MULTI_SHEET_MESSAGE);
                }
                $reader->setReadDataOnly(true);

                return $reader->load($path);
            } catch (FingerprintConversionException $exception) {
                throw $exception;
            } catch (Throwable) {
                continue;
            }
        }

        throw FingerprintConversionException::fileNotRecognized('File tidak bisa dibaca. Unggah file ekspor mesin finger print berformat XLS, XLSX, atau CSV.');
    }

    private function parse(Worksheet $sheet): FingerprintFile
    {
        if (! $this->isDaftarCatatan($sheet)) {
            throw FingerprintConversionException::fileNotRecognized();
        }

        [$start, $end, $printedAt] = $this->header($sheet);
        $dayColumns = $this->dayColumns($sheet, $start, $end);

        $rows = [];
        $highestRow = $sheet->getHighestDataRow();
        for ($row = self::FIRST_DATA_ROW; $row <= $highestRow; $row++) {
            $machineId = $this->machineId($sheet->getCell('A'.$row)->getValue());
            if ($machineId === null) {
                continue;
            }

            $scans = [];
            foreach ($dayColumns as $column => $date) {
                $times = $this->times($sheet->getCell($column.$row)->getValue());
                if ($times !== []) {
                    $scans[$date] = $times;
                }
            }

            // ID yang muncul dua kali digabung (jamnya disatukan).
            if (isset($rows[$machineId])) {
                foreach ($scans as $date => $times) {
                    $merged = array_values(array_unique([...($rows[$machineId]['scans'][$date] ?? []), ...$times]));
                    sort($merged);
                    $rows[$machineId]['scans'][$date] = $merged;
                }
                ksort($rows[$machineId]['scans']);

                continue;
            }

            $name = trim((string) $sheet->getCell('B'.$row)->getValue());
            $rows[$machineId] = [
                'row_number' => $row,
                'machine_id' => $machineId,
                'machine_name' => $name === '' ? null : mb_substr($name, 0, 100),
                'scans' => $scans,
            ];
        }

        if ($rows === []) {
            throw FingerprintConversionException::fileNotRecognized('File "Daftar Catatan" tidak berisi satu pun ID mesin.');
        }

        return new FingerprintFile($start, $end, $printedAt, array_values($rows));
    }

    private function isDaftarCatatan(Worksheet $sheet): bool
    {
        $text = fn (string $cell) => mb_strtolower(trim((string) $sheet->getCell($cell)->getValue()));

        return $text('A1') === 'daftar catatan'
            && str_starts_with($text('A2'), 'periode')
            && $text('A3') === 'no'
            && $text('B3') === 'nama';
    }

    /**
     * Rentang periode & tanggal cetak dari baris 2.
     *
     * @return array{0: Carbon, 1: Carbon, 2: ?Carbon}
     */
    private function header(Worksheet $sheet): array
    {
        $range = null;
        $printedAt = null;
        $afterPrintedLabel = false;
        $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn(2));

        for ($column = 1; $column <= $lastColumn; $column++) {
            $value = $sheet->getCell([$column, 2])->getValue();
            $text = trim((string) $value);
            if ($text === '') {
                continue;
            }

            if ($range === null && preg_match('#'.self::DATE.'.*~.*'.self::DATE.'#', $text) === 1) {
                preg_match_all('#'.self::DATE.'#', $text, $dates, PREG_SET_ORDER);
                $range = [$this->date($dates[0]), $this->date($dates[1])];

                continue;
            }
            if (str_starts_with(mb_strtolower($text), 'dicetak')) {
                $afterPrintedLabel = true;
                if (preg_match('#'.self::DATE.'#', $text, $date) === 1) {
                    $printedAt = $this->date($date);
                }

                continue;
            }
            if ($afterPrintedLabel && $printedAt === null) {
                $printedAt = is_numeric($value)
                    ? Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay()
                    : (preg_match('#'.self::DATE.'#', $text, $date) === 1 ? $this->date($date) : null);
            }
        }

        if ($range === null || $range[0] === null || $range[1] === null || $range[0]->greaterThan($range[1])) {
            throw FingerprintConversionException::fileNotRecognized('Periode di baris 2 file "Daftar Catatan" tidak terbaca (format dd/mm/yyyy ~ dd/mm/yyyy).');
        }

        return [$range[0], $range[1], $printedAt];
    }

    /**
     * Kolom tanggal di baris 3 -> tanggal "YYYY-MM-DD", hanya yang di dalam rentang file.
     *
     * @return array<string, string>
     */
    private function dayColumns(Worksheet $sheet, Carbon $start, Carbon $end): array
    {
        $columns = [];
        $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn(3));

        for ($column = 3; $column <= $lastColumn; $column++) {
            $value = trim((string) $sheet->getCell([$column, 3])->getValue());
            if (! ctype_digit($value) || (int) $value < 1 || (int) $value > 31) {
                continue;
            }

            // Rentang lintas bulan: nomor >= tanggal mulai milik bulan awal, sisanya bulan akhir.
            $month = (int) $value >= $start->day ? $start : $end;
            if ((int) $value > $month->daysInMonth) {
                continue;
            }
            $date = $month->copy()->setDay((int) $value);
            if ($date->betweenIncluded($start, $end)) {
                $columns[Coordinate::stringFromColumnIndex($column)] = $date->toDateString();
            }
        }

        if ($columns === []) {
            throw FingerprintConversionException::fileNotRecognized('Baris 3 file "Daftar Catatan" tidak berisi nomor tanggal.');
        }

        return $columns;
    }

    private function machineId(mixed $value): ?string
    {
        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }
        $id = trim((string) $value);

        return $id === '' ? null : mb_substr($id, 0, 20);
    }

    /**
     * Jam-jam di satu sel: teks "06:19\n14:13" atau angka waktu Excel (pecahan hari).
     *
     * @return list<string> "HH:MM" urut naik tanpa duplikat
     */
    private function times(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_float($value) || is_int($value)) {
            $minutes = (int) round(fmod((float) $value, 1) * 1440) % 1440;

            return [sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60)];
        }

        preg_match_all('/(?<!\d)(\d{1,2}):(\d{2})(?!\d)/', (string) $value, $matches, PREG_SET_ORDER);
        $times = [];
        foreach ($matches as [, $hour, $minute]) {
            if ((int) $hour < 24 && (int) $minute < 60) {
                $times[] = sprintf('%02d:%02d', (int) $hour, (int) $minute);
            }
        }
        $times = array_values(array_unique($times));
        sort($times);

        return $times;
    }

    /** @param  array<int, string>  $match  hasil pola DATE: [_, dd, mm, yyyy] */
    private function date(array $match): ?Carbon
    {
        [, $day, $month, $year] = $match;

        return checkdate((int) $month, (int) $day, (int) $year)
            ? Carbon::create((int) $year, (int) $month, (int) $day)->startOfDay()
            : null;
    }
}
