<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\AttendanceRecordRequest;
use App\Services\Attendance\AttendanceRecords;
use App\Services\Attendance\AttendanceRecordSheet;
use App\Support\ApiResponse;
use App\Support\Paginated;
use App\Support\TableWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * REKAP DAFTAR HADIR (desain v2 Bagian E1, rekap-hadir.lihat): semua absen, satu baris per karyawan per tanggal.
 *
 *   GET /attendance-records           daftar berhalaman (query: lihat AttendanceRecordRequest)
 *   GET /attendance-records/summary   4 kartu + per sub unit + peringkat (filter halaman saja)
 *   GET /attendance-records/export    file Excel 23 kolom (query sama dengan daftar)
 *
 * Admin Sub Unit: karyawan yang bertugas di sub unitnya pada tanggal absen.
 */
class AttendanceRecordController extends Controller
{
    public function __construct(private AttendanceRecords $records) {}

    /**
     * Daftar Rekap Daftar Hadir
     */
    public function index(AttendanceRecordRequest $request): JsonResponse
    {
        $page = Paginated::ofQuery($this->records->query($request->filters()), $request->input('per_page'), $request->input('page'));
        $page['items'] = $this->records->hydrate($page['items']);

        return ApiResponse::success($page, 'Rekap daftar hadir.');
    }

    /**
     * Ringkasan Rekap Daftar Hadir
     */
    public function summary(AttendanceRecordRequest $request): JsonResponse
    {
        return ApiResponse::success($this->records->summary($request->pageFilters()), 'Ringkasan rekap daftar hadir.');
    }

    /**
     * Ekspor Rekap Daftar Hadir (Excel)
     *
     * Mengirim file .xlsx; nama file di header Content-Disposition.
     */
    public function export(AttendanceRecordRequest $request): BinaryFileResponse
    {
        $filters = $request->filters();
        $rows = [];
        foreach ($this->records->query($filters)->get()->chunk(500) as $chunk) {
            foreach ($this->records->hydrate($chunk) as $item) {
                $rows[] = AttendanceRecordSheet::row($item);
            }
        }
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);

        return TableWorkbook::download(
            "Rekap Daftar Hadir {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}.xlsx",
            'Rekap Daftar Hadir',
            "Periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}",
            AttendanceRecordSheet::HEADERS,
            $rows,
        );
    }
}
