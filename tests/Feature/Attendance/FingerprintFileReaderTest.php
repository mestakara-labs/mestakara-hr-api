<?php

namespace Tests\Feature\Attendance;

use App\Services\Attendance\Fingerprint\FingerprintFile;
use App\Services\Attendance\Fingerprint\FingerprintFileReader;
use App\Services\Attendance\Fingerprint\FingerprintSampleWorkbook;
use App\Support\FingerprintConversionException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * Pembaca file ekspor mesin finger print ("Daftar Catatan"): tata letak, rentang periode sebagian bulan,
 * sel berisi beberapa jam, format XLSX / XLS / CSV, dan file yang bukan laporan mesin.
 */
class FingerprintFileReaderTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_reads_header_ids_and_scans_of_a_partial_month_file(): void
    {
        $file = $this->read(FingerprintSampleWorkbook::build('2026-07-01', '2026-07-25', [
            ['machine_id' => '1218', 'machine_name' => 'YANTO ANGGARA', 'scans' => [
                '2026-07-02' => ['14:13', '06:19'],
                '2026-07-03' => ['06:14', '12:00', '17:13'],
            ]],
            ['machine_id' => '107', 'machine_name' => 'ALYSSA KHAIRAFA', 'scans' => []],
        ], printedAt: '2026-07-27'));

        $this->assertSame(['2026-07-01', '2026-07-25', '2026-07-27'], [
            $file->periodStart->toDateString(), $file->periodEnd->toDateString(), $file->printedAt?->toDateString(),
        ]);
        $this->assertSame('2026-07', $file->month());
        $this->assertSame([2, 1, 5], [count($file->rows), $file->idsWithScan(), $file->totalScans()]);
        $this->assertSame([
            'row_number' => 5,
            'machine_id' => '1218',
            'machine_name' => 'YANTO ANGGARA',
            'scans' => ['2026-07-02' => ['06:19', '14:13'], '2026-07-03' => ['06:14', '12:00', '17:13']],
        ], $file->rows[0]);
        $this->assertSame([], $file->rows[1]['scans']);
    }

    public function test_reads_xls_and_csv_exports(): void
    {
        foreach (['Xls' => 'xls', 'Csv' => 'csv'] as $writer => $extension) {
            $file = $this->read(FingerprintSampleWorkbook::sample('2026-10'), $writer, $extension);

            $this->assertSame([3, 7, '2026-10'], [count($file->rows), $file->totalScans(), $file->month()], $writer);
        }
    }

    public function test_file_spanning_two_months_has_no_single_month(): void
    {
        $file = $this->read(FingerprintSampleWorkbook::build('2026-09-26', '2026-10-25', [
            ['machine_id' => '1', 'machine_name' => 'A', 'scans' => ['2026-09-30' => ['07:00'], '2026-10-01' => ['07:05']]],
        ]));

        $this->assertNull($file->month());
        $this->assertSame(['2026-09-30', '2026-10-01'], array_keys($file->rows[0]['scans']));
    }

    public function test_rejects_a_file_that_is_not_a_daftar_catatan_report(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'Template Daftar Hadir');

        $this->assertRejected($spreadsheet, 'bukan laporan "Daftar Catatan"');
    }

    public function test_rejects_a_workbook_with_more_than_one_sheet(): void
    {
        $spreadsheet = FingerprintSampleWorkbook::sample('2026-10');
        $spreadsheet->createSheet()->setTitle('Rekap');

        $this->assertRejected($spreadsheet, 'lebih dari 1 sheet');
    }

    public function test_rejects_a_file_that_cannot_be_read(): void
    {
        $path = $this->temporaryPath('bin');
        file_put_contents($path, random_bytes(64));

        try {
            app(FingerprintFileReader::class)->read($path);
            $this->fail('File acak harus ditolak.');
        } catch (FingerprintConversionException $exception) {
            $this->assertSame(FingerprintConversionException::FILE_NOT_RECOGNIZED, $exception->errorCode);
        }
    }

    private function assertRejected(Spreadsheet $spreadsheet, string $message): void
    {
        try {
            $this->read($spreadsheet);
            $this->fail('File harus ditolak.');
        } catch (FingerprintConversionException $exception) {
            $this->assertSame(FingerprintConversionException::FILE_NOT_RECOGNIZED, $exception->errorCode);
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function read(Spreadsheet $spreadsheet, string $writer = 'Xlsx', string $extension = 'xlsx'): FingerprintFile
    {
        $path = $this->temporaryPath($extension);
        IOFactory::createWriter($spreadsheet, $writer)->save($path);

        return app(FingerprintFileReader::class)->read($path);
    }

    private function temporaryPath(string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fp').'.'.$extension;
        $this->files[] = $path;

        return $path;
    }
}
