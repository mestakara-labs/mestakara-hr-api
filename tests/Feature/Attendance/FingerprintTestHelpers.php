<?php

namespace Tests\Feature\Attendance;

use App\Services\Attendance\Fingerprint\FingerprintSampleWorkbook;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Pembantu pengujian Konversi Finger Print: membuat file "Daftar Catatan" sintetis dan mengunggahnya.
 * Pakai bersama AttendanceTestHelpers (karyawan). Periode uji: Oktober 2026.
 */
trait FingerprintTestHelpers
{
    /**
     * @param  list<array{machine_id: string, machine_name?: ?string, scans?: array<string, list<string>>}>  $rows
     */
    protected function fingerprintFile(array $rows, string $start = '2026-10-01', string $end = '2026-10-31'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'fp').'.xlsx';
        (new Xlsx(FingerprintSampleWorkbook::build($start, $end, $rows)))->save($path);

        return new UploadedFile($path, 'Daftar Catatan.xlsx', null, null, true);
    }

    /**
     * @param  list<array{machine_id: string, machine_name?: ?string, scans?: array<string, list<string>>}>  $rows
     * @param  array<string, mixed>  $extra
     */
    protected function uploadFingerprint(array $rows, string $period = '2026-10', string $category = 'casual', array $extra = [], string $start = '2026-10-01', string $end = '2026-10-31'): TestResponse
    {
        return $this->post('/api/v1/fingerprint-conversions', [
            'file' => $this->fingerprintFile($rows, $start, $end),
            'period' => $period,
            'employee_category' => $category,
            ...$extra,
        ], ['Accept' => 'application/json']);
    }
}
