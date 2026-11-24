<?php

namespace App\Support;

use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * FILE EXCEL TABEL SEDERHANA untuk ekspor daftar web (Akun & Perangkat, Rekap Daftar Hadir, Rekap Lembur):
 *
 *   baris 1     judul (tebal)
 *   baris 2     perusahaan
 *   baris 3     keterangan (periode / filter), boleh kosong
 *   baris 5     header abu-abu: No · kolom …
 *   baris 6 …   data
 *
 * Angka (int/float) ditulis sebagai angka dengan format ribuan; teks selalu teks (NIK tidak berubah jadi angka).
 * $sections = tabel tambahan (mis. ringkasan), masing-masing di lembar sendiri dengan susunan yang sama.
 */
class TableWorkbook
{
    private const HEADER_ROW = 5;

    private const HEADER_GREY = 'D9D9D9';

    /**
     * @param  list<string>  $headers  judul kolom (tanpa "No")
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<array{title: string, headers: list<string>, rows: iterable<list<string|int|float|null>>}>  $sections
     */
    public static function download(string $fileName, string $title, ?string $note, array $headers, iterable $rows, array $sections = []): BinaryFileResponse
    {
        $path = self::write($title, $note, $headers, $rows, $sections);

        return response()
            ->file($path, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.Str::ascii($fileName).'"; filename*=UTF-8\'\''.rawurlencode($fileName),
            ])
            ->deleteFileAfterSend();
    }

    /**
     * Tulis file, kembalikan path file sementaranya.
     *
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<array{title: string, headers: list<string>, rows: iterable<list<string|int|float|null>>}>  $sections
     */
    public static function write(string $title, ?string $note, array $headers, iterable $rows, array $sections = []): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName(DocumentStyle::FONT)->setSize(DocumentStyle::FONT_SIZE);
        self::fillSheet($spreadsheet->getActiveSheet(), $title, $note, $headers, $rows);
        foreach ($sections as $section) {
            self::fillSheet($spreadsheet->createSheet(), $section['title'], $note, $section['headers'], $section['rows']);
        }
        $spreadsheet->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'tabel-');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    private static function fillSheet(Worksheet $sheet, string $title, ?string $note, array $headers, iterable $rows): void
    {
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title), 0, 31));

        $sheet->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', DocumentStyle::COMPANY);
        if ($note !== null) {
            $sheet->setCellValueExplicit('A3', $note, DataType::TYPE_STRING);
        }

        $columns = ['No', ...$headers];
        foreach ($columns as $index => $header) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($index + 1).self::HEADER_ROW, $header, DataType::TYPE_STRING);
        }

        $row = self::HEADER_ROW;
        foreach ($rows as $values) {
            $row++;
            $sheet->setCellValue("A{$row}", $row - self::HEADER_ROW);
            foreach (array_values($values) as $index => $value) {
                $cell = Coordinate::stringFromColumnIndex($index + 2).$row;
                if ($value === null) {
                    continue;
                }
                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValue($cell, $value);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(is_int($value) ? '#,##0' : '#,##0.0');
                } else {
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                }
            }
        }

        $lastColumn = Coordinate::stringFromColumnIndex(count($columns));
        $sheet->getStyle('A'.self::HEADER_ROW.":{$lastColumn}{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $header = $sheet->getStyle('A'.self::HEADER_ROW.":{$lastColumn}".self::HEADER_ROW);
        $header->getFont()->setBold(true);
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_GREY);
        $header->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A'.self::HEADER_ROW.":A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        ExcelColumnFit::apply($sheet, self::HEADER_ROW, $row);
        $sheet->freezePane('A'.(self::HEADER_ROW + 1));
        $sheet->setSelectedCell('A1');
    }
}
