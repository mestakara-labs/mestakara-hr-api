<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceImportType;
use App\Enums\EmployeeCategory;
use App\Models\OvertimeEntry;
use App\Models\OvertimeSetting;
use App\Services\Employee\EmployeeExportWorkbook;
use App\Support\DocumentStyle;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Menulis FILE EXCEL template LEMBUR REGULER / LEMBUR DW satu periode (tata letak: OvertimeLayout,
 * kolom identitas sama dengan template Daftar Hadir):
 *
 *   - sudah terisi lembur jenis itu yang tersimpan, ditambah baris kosong BERUMUS untuk lembur baru
 *   - identitas (nama, jabatan, status, sub unit, kode afd, objek, kelompok upah, cost center & uraiannya)
 *     = VLOOKUP No. Registrasi (Tetap & PKWT: NIK) ke sheet tersembunyi "Data Karyawan"; Durasi = MOD(selesai − mulai; 1)
 *     (lembur lewat tengah malam terhitung benar). Total Rupiah = rumus per baris (totalPayFormula()). Catatan: baris kosong berumus ikut diurutkan, jadi saat
 *     diurutkan A–Z baris kosong berada di atas (keputusan pengguna)
 *   - semua sel baris data TIDAK dikunci, termasuk kolom abu-abu berumus: boleh diedit (isiannya tidak dibaca saat
 *     unggah; identitas selalu diambil dari No. Registrasi). Excel menolak urut & hapus baris yang berisi sel terkunci
 *   - sheet diproteksi (judul dikunci) dengan izin: filter, urut, sisip baris, sembunyikan baris, hapus baris
 *   - Tanggal divalidasi dalam periode (dd/mm/yyyy)
 *   - baris 4 = baris filter abu-abu (lihat TemplateFilterRow); dibekukan: judul (baris 1–4) & kolom sampai Jabatan
 */
class OvertimeTemplateWorkbook
{
    /** Latar kolom yang terisi otomatis (rumus). */
    private const FORMULA_FILL = 'F2F2F2';

    /**
     * @param  Collection<string, PeriodEmployee>  $employees  karyawan yang dihitung dalam periode
     * @param  Collection<int, OvertimeEntry>  $entries  lembur jenis itu yang tersimpan (dengan relasi employee)
     */
    public function write(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, Collection $employees, Collection $entries): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName(DocumentStyle::FONT)->setSize(DocumentStyle::FONT_SIZE);
        $sheet = $spreadsheet->getActiveSheet()->setTitle(OvertimeLayout::sheetTitle($type));

        $first = OvertimeLayout::FIRST_DATA_ROW;
        $lastRow = $first + $entries->count() + OvertimeLayout::BLANK_ROWS - 1;
        $lastColumn = OvertimeLayout::lastLetter();

        $this->writeHeader($sheet, $period, $type, $category, $lastColumn);
        TemplateFilterRow::apply($sheet, OvertimeLayout::FILTER_ROW, OvertimeLayout::HEADER_ROW, $lastColumn);
        $this->writeRows($sheet, $category, $entries->values(), $lastRow);
        $this->styleBody($sheet, $period, $lastColumn, $lastRow);
        $this->writeDataSheet($spreadsheet, $category, $employees);
        $this->writeListSheet($spreadsheet, $period, $type);
        $this->writeGuideSheet($spreadsheet, $type, $category);
        TemplateRecapSheet::overtime($spreadsheet, $period, OvertimeLayout::sheetTitle($type), $category, $employees);   // sheet ke-2

        $sheet->setAutoFilter('A'.OvertimeLayout::FILTER_ROW.":{$lastColumn}{$lastRow}");
        $sheet->freezePane(Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString(OvertimeLayout::LAST_FROZEN_COLUMN) + 1).$first);
        // Nilai false = TIDAK dilarang: filter, urut, ubah lebar kolom, sembunyikan / sisip / hapus baris.
        $sheet->getProtection()->setSheet(true)->setAutoFilter(false)->setSort(false)->setFormatColumns(false)
            ->setFormatRows(false)->setInsertRows(false)->setDeleteRows(false);
        $spreadsheet->setActiveSheetIndex(0);

        // Rumus TIDAK dihitung di server (ribuan VLOOKUP bisa memakan menit); Excel menghitungnya saat file dibuka.
        $path = tempnam(sys_get_temp_dir(), 'template-lembur-');
        (new Xlsx($spreadsheet))->setPreCalculateFormulas(false)->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function writeHeader(Worksheet $sheet, AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, string $lastColumn): void
    {
        // Judul per kategori, mis. "LEMBUR REGULER KARYAWAN DAILY WORKER — UNIT AGROWISATA — Periode: Oktober 2026".
        $title = mb_strtoupper(OvertimeLayout::sheetTitle($type).' '.$category->label()).' — UNIT AGROWISATA — Periode: '.$period->label();
        $sheet->setCellValue('A'.OvertimeLayout::TITLE_ROW, $title);
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $header = OvertimeLayout::HEADER_ROW;
        $headerEnd = OvertimeLayout::HEADER_END_ROW;
        foreach (OvertimeLayout::COLUMNS as $key => [$letter, $label, $width]) {
            $sheet->setCellValue("{$letter}{$header}", $key === 'registration_number' ? OvertimeLayout::keyLabel($category) : $label);
            $sheet->mergeCells("{$letter}{$header}:{$letter}{$headerEnd}");
            $sheet->getColumnDimension($letter)->setWidth($width);
        }
        $sheet->getStyle("A{$header}:{$lastColumn}{$headerEnd}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => EmployeeExportWorkbook::HEADER_BLUE]],
        ]);
    }

    /**
     * Baris lembur tersimpan + baris kosong cadangan, semuanya dengan rumus identitas & durasi.
     *
     * @param  Collection<int, OvertimeEntry>  $entries
     */
    private function writeRows(Worksheet $sheet, EmployeeCategory $category, Collection $entries, int $lastRow): void
    {
        $registration = OvertimeLayout::letter('registration_number');
        $start = OvertimeLayout::letter('start_time');
        $end = OvertimeLayout::letter('end_time');
        $dataColumnCount = count($this->dataColumns($category));
        $settings = OvertimeSetting::current();
        $data = "'".OvertimeLayout::DATA_SHEET_TITLE."'!\$A:\$".Coordinate::stringFromColumnIndex($dataColumnCount);

        for ($row = OvertimeLayout::FIRST_DATA_ROW; $row <= $lastRow; $row++) {
            $key = "{$registration}{$row}";

            $this->setFormula($sheet, OvertimeLayout::letter('no').$row, "=IF({$key}=\"\",\"\",ROW()-".(OvertimeLayout::FIRST_DATA_ROW - 1).')');
            foreach (OvertimeLayout::COLUMNS as $column => [$letter, , , $lookup]) {
                if ($lookup !== null) {
                    $notFound = $column === 'name' ? '"'.OvertimeLayout::keyLabel($category).' tidak ditemukan"' : '""';
                    // {$key}&"" = No. Registrasi / NIK sebagai teks (angka yang diketik tetap ketemu).
                    $this->setFormula($sheet, "{$letter}{$row}", "=IF({$key}=\"\",\"\",IFERROR(VLOOKUP({$key}&\"\",{$data},{$lookup},FALSE),{$notFound}))");
                }
            }
            $this->setFormula($sheet, OvertimeLayout::letter('duration').$row, "=IF(OR({$start}{$row}=\"\",{$end}{$row}=\"\"),\"\",IFERROR(MOD({$end}{$row}-{$start}{$row},1),\"\"))");
            $this->setFormula($sheet, OvertimeLayout::letter('total_pay').$row, $this->totalPayFormula($settings, $category, $row, $data, $dataColumnCount));

            $entry = $entries->get($row - OvertimeLayout::FIRST_DATA_ROW);
            if ($entry === null) {
                continue;
            }
            $employeeKey = OvertimeLayout::keyOf($entry->employee, $category);
            if ($employeeKey !== null) {
                $sheet->setCellValueExplicit($key, $employeeKey, DataType::TYPE_STRING);
            }
            $sheet->setCellValue(OvertimeLayout::letter('date').$row, ExcelDate::PHPToExcel($entry->date));
            $sheet->setCellValue("{$start}{$row}", $this->timeFraction($entry->start_time));
            $sheet->setCellValue("{$end}{$row}", $this->timeFraction($entry->end_time));
            $sheet->setCellValueExplicit(OvertimeLayout::letter('description').$row, $entry->description, DataType::TYPE_STRING);
        }
    }

    private function styleBody(Worksheet $sheet, AttendancePeriod $period, string $lastColumn, int $lastRow): void
    {
        $first = OvertimeLayout::FIRST_DATA_ROW;
        $range = fn (string $key) => OvertimeLayout::letter($key).$first.':'.OvertimeLayout::letter($key).$lastRow;

        // Seluruh baris (sampai kolom paling kanan) tidak dikunci; kalau masih ada sel terkunci, Excel menolak hapus baris.
        $sheet->getStyle("{$first}:{$lastRow}")->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
        $sheet->getStyle("A{$first}:{$lastColumn}{$lastRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'A6A6A6']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            // Tidak dikunci: Excel hanya bisa mengurutkan & menghapus baris yang semua selnya tidak dikunci.
            'protection' => ['locked' => Protection::PROTECTION_UNPROTECTED],
        ]);
        $sheet->getStyle($range('registration_number'))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle($range('date'))->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        foreach (['start_time', 'end_time', 'duration'] as $key) {
            $sheet->getStyle($range($key))->getNumberFormat()->setFormatCode('hh:mm');
        }
        $sheet->getStyle($range('total_pay'))->getNumberFormat()->setFormatCode('#,##0');
        foreach (['no', 'afdeling_code', 'date', 'start_time', 'end_time', 'duration'] as $key) {
            $sheet->getStyle($range($key))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
        foreach (OvertimeLayout::COLUMNS as $key => [, , , $lookup]) {
            if ($lookup !== null || $key === 'duration' || $key === 'total_pay') {
                $sheet->getStyle($range($key))->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::FORMULA_FILL);
            }
        }

        $dateValidation = (new DataValidation)
            ->setType(DataValidation::TYPE_DATE)
            ->setOperator(DataValidation::OPERATOR_BETWEEN)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setAllowBlank(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Tanggal di luar periode')
            ->setError('Isi tanggal dalam periode '.$period->label().' (dd/mm/yyyy).')
            ->setFormula1((string) ExcelDate::PHPToExcel($period->start()))
            ->setFormula2((string) ExcelDate::PHPToExcel($period->end()));
        $sheet->setDataValidation($range('date'), $dateValidation);
    }

    /**
     * Sheet tersembunyi "Data Karyawan": No. Registrasi (Tetap & PKWT: NIK) + identitas sesuai urutan VLOOKUP di OvertimeLayout::COLUMNS,
     * lalu Tarif / Jam (round(Gaji Pokok ÷ pembagi upah sejam), sama dengan sheet Rekap). Tarif kosong bila skema upah
     * belum diatur, atau untuk Tetap & PKWT (skema upahnya ditunda) → Total Rupiah kosong.
     *
     * @param  Collection<string, PeriodEmployee>  $employees
     */
    private function writeDataSheet(Spreadsheet $spreadsheet, EmployeeCategory $category, Collection $employees): void
    {
        $sheet = $spreadsheet->createSheet()->setTitle(OvertimeLayout::DATA_SHEET_TITLE);
        $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        foreach ($this->dataColumns($category) as $index => $title) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($index + 1).'1', $title);
        }

        $settings = OvertimeSetting::current();
        $rateColumn = Coordinate::stringFromColumnIndex(count($this->dataColumns($category)));
        $row = 2;
        foreach ($employees as $item) {
            $employeeKey = OvertimeLayout::keyOf($item->employee, $category);
            if ($employeeKey === null) {
                continue;
            }
            $values = [
                $employeeKey,
                $item->employee->name,
                $item->positionTitle(),
                $item->employee->employment_status,
                $item->subUnit()['name'] ?? null,
                $item->subUnit()['afdeling_code'] ?? null,
                $item->placementObjectName(),
                $item->payrollGroupName(),
                $item->costCenter?->costCenter->code,
                $item->costCenter?->costCenter->name,
            ];
            foreach ($values as $index => $value) {
                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($index + 1).$row, (string) $value, DataType::TYPE_STRING);
            }
            if ($category->isDailyWage() && $item->scheme !== null && (float) $settings->hourly_divisor > 0) {
                $sheet->setCellValue("{$rateColumn}{$row}", (int) round($item->scheme->base_salary / (float) $settings->hourly_divisor));
            }
            $row++;
        }
    }

    /** @return list<string> judul kolom sheet "Data Karyawan" (kolom 1 = No. Registrasi / NIK, lalu sesuai nomor VLOOKUP, terakhir Tarif / Jam) */
    private function dataColumns(EmployeeCategory $category): array
    {
        $titles = [1 => OvertimeLayout::keyLabel($category)];
        foreach (OvertimeLayout::COLUMNS as [, $label, , $lookup]) {
            if ($lookup !== null) {
                $titles[$lookup] = rtrim($label, '*');
            }
        }
        ksort($titles);
        $titles[] = OvertimeLayout::HOURLY_RATE_TITLE;

        return array_values($titles);
    }

    /**
     * Rumus Total Rupiah satu baris. Aturan lembur dihitung per TANGGAL (sama dengan Rekap & Daftar Upah):
     *
     *   jam tanggal  = jumlah durasi semua baris karyawan itu pada tanggal itu
     *   upah tanggal = round_to(tarif × (min(jam, 1) × pengali jam pertama + max(jam − 1, 0) × pengali jam ke-2 dst.), pembulatan)
     *                  pengali jam ke-2 dst.: Casual & Daily Worker = pengali jam pertama (semua jam 1,5); Tetap & PKWT = pengali berikutnya
     *   baris        = round(upah tanggal × menit baris ÷ menit tanggal)   (dibagi proporsional ke tiap baris)
     *
     * Kosong bila No. Registrasi / tanggal / durasi kosong, atau tarif tidak ada (skema belum diatur, Tetap & PKWT).
     */
    private function totalPayFormula(OvertimeSetting $settings, EmployeeCategory $category, int $row, string $data, int $rateColumnIndex): string
    {
        $first = rtrim(rtrim(number_format((float) $settings->first_hour_multiplier, 4, '.', ''), '0'), '.');
        $next = rtrim(rtrim(number_format($settings->nextHourMultiplierFor($category), 4, '.', ''), '0'), '.');
        $step = max((int) $settings->rounding, 1);
        $key = OvertimeLayout::letter('registration_number');
        $date = OvertimeLayout::letter('date');
        $duration = OvertimeLayout::letter('duration');

        $rate = "VLOOKUP({$key}{$row}&\"\",{$data},{$rateColumnIndex},FALSE)";
        $dateMinutes = "ROUND(SUMIFS(\${$duration}:\${$duration},\${$key}:\${$key},{$key}{$row},\${$date}:\${$date},{$date}{$row})*1440,0)";
        $hours = "({$dateMinutes}/60)";
        $datePay = "ROUND({$rate}*(MIN({$hours},1)*{$first}+MAX({$hours}-1,0)*{$next})/{$step},0)*{$step}";

        return "=IF(OR({$key}{$row}=\"\",{$date}{$row}=\"\",{$duration}{$row}=\"\",IFERROR({$rate},0)=0),\"\",IFERROR(ROUND({$datePay}*ROUND({$duration}{$row}*1440,0)/{$dateMinutes},0),\"\"))";
    }

    private function writeListSheet(Spreadsheet $spreadsheet, AttendancePeriod $period, AttendanceImportType $type): void
    {
        $sheet = $spreadsheet->createSheet()->setTitle(OvertimeLayout::LIST_SHEET_TITLE);
        $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $sheet->setCellValue('A1', 'Periode');
        $sheet->setCellValueExplicit(OvertimeLayout::PERIOD_CELL, $period->period, DataType::TYPE_STRING);
        $sheet->setCellValue('A2', 'Jenis');
        $sheet->setCellValueExplicit(OvertimeLayout::TYPE_CELL, $type->value, DataType::TYPE_STRING);
    }

    private function writeGuideSheet(Spreadsheet $spreadsheet, AttendanceImportType $type, EmployeeCategory $category): void
    {
        $settings = OvertimeSetting::current();
        $sheet = $spreadsheet->createSheet(1)->setTitle(OvertimeLayout::GUIDE_SHEET_TITLE);
        $sheet->getColumnDimension('A')->setWidth(110);
        $lines = [
            'PETUNJUK PENGISIAN '.mb_strtoupper(OvertimeLayout::sheetTitle($type)),
            '',
            '1. Satu baris = satu karyawan, satu tanggal, satu rentang jam. Boleh lebih dari satu baris per tanggal asal jamnya tidak tumpang tindih.',
            OvertimeLayout::usesNik($category)
                ? '2. Isi NIK (karyawan Tetap & PKWT aktif yang punya NIK). Kolom bertanda * (nama, jabatan, status, sub unit,'
                : '2. Isi No. Registrasi (karyawan Casual & DW aktif yang punya No. Registrasi). Kolom bertanda * (nama, jabatan, status, sub unit,',
            '   kode afd, objek, kelompok upah, cost center, uraian cost center, durasi) terisi otomatis; boleh diubah, tetapi tidak dibaca saat unggah.',
            '   Baris boleh disisipkan, disembunyikan, atau dihapus (klik kanan nomor baris).',
            '3. Tanggal format DD/MM/YYYY dalam periode. Jam format HH:MM (17:00 atau 17.00). Jam selesai lebih kecil dari jam mulai = lewat tengah malam.',
            '4. Uraian Pekerjaan wajib diisi.',
            '5. Gunakan baris abu-abu (baris 4) untuk filter & urut.',
            '   Total Rupiah (kolom paling kanan) terisi otomatis: upah lembur per tanggal dibagi ke tiap baris sesuai durasinya;',
            '   kosong bila skema upah belum diatur'.(OvertimeLayout::usesNik($category) ? ' (skema upah Tetap & PKWT belum tersedia).' : '.'),
            '6. Mengunggah ulang MENGGANTIKAN seluruh lembur jenis ini hasil unggahan sebelumnya pada periode ini.',
            '   Untuk karyawan di file, lembur jenis ini dari aplikasi mobile & input manual DIGANTI isi file (disimpan sebagai referensi);',
            '   baris yang sama persis dengannya dilewati. Baris yang bertabrakan dengan lembur jenis lain SALAH dan menolak seluruh unggahan.',
            '7. Unggah daftar hadir lebih dulu. Lembur pada tanggal berkode I, S, M, atau C = salah; tanggal berkode L atau kosong = peringatan.',
            "8. Total lembur (reguler + DW) lebih dari {$settings->max_hours_per_day} jam per hari atau {$settings->max_hours_per_week} jam per minggu (Senin–Minggu) = peringatan.",
        ];
        foreach ($lines as $index => $line) {
            $sheet->setCellValue('A'.($index + 1), $line);
        }
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
    }

    /** Tulis rumus langsung sebagai rumus (lebih cepat daripada setCellValue yang menebak jenis isinya). */
    private function setFormula(Worksheet $sheet, string $cell, string $formula): void
    {
        $sheet->setCellValueExplicit($cell, $formula, DataType::TYPE_FORMULA);
    }

    /** "17:30:00" -> pecahan hari Excel (0,7291…). */
    private function timeFraction(string $time): float
    {
        return ((int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2)) / 1440;
    }
}
