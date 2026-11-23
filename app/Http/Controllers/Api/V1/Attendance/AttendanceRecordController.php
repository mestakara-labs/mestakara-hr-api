<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\AttendanceRecordRequest;
use App\Services\Attendance\AttendanceRecords;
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
    private const EXPORT_HEADERS = [
        'Karyawan', 'NIK', 'No. Registrasi', 'Status Karyawan', 'Jabatan', 'Bidang', 'Subunit', 'Objek Penempatan', 'Regu',
        'Tanggal', 'Mode', 'Shift', 'Jam Masuk', 'Lokasi Masuk', 'Jarak Masuk (m)', 'Akurasi Masuk (m)', 'Ket. Masuk',
        'Jam Pulang', 'Lokasi Pulang', 'Jarak Pulang (m)', 'Ket. Pulang', 'Tanda', 'Dicatat Oleh',
    ];

    private const FLAG_LABELS = [
        'outside_area' => 'Di luar area', 'offline' => 'Offline', 'by_supervisor' => 'Oleh atasan', 'field_duty' => 'Dinas luar',
        'manual' => 'Manual', 'rejected_period_locked' => 'Ditolak: periode dikunci',
    ];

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
                $rows[] = $this->exportRow($item);
            }
        }
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);

        return TableWorkbook::download(
            "Rekap Daftar Hadir {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}.xlsx",
            'Rekap Daftar Hadir',
            "Periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}",
            self::EXPORT_HEADERS,
            $rows,
        );
    }

    /** @return list<string|int|null> */
    private function exportRow(array $item): array
    {
        $employee = $item['employee'];
        $in = $item['clock_in'];
        $out = $item['clock_out'];
        $shift = $item['shift'];
        $recorder = $item['recorded_by'];

        return [
            $employee['name'], $employee['nik'], $employee['registration_number'], $employee['employment_status'],
            $employee['position_title'], $employee['division_name'], $employee['sub_unit']['name'] ?? null,
            $employee['placement_object_name'], $employee['work_group_name'],
            Carbon::parse($item['date'])->format('d-m-Y'),
            $item['mode'] === 'field_duty' ? 'Dinas Luar' : 'Reguler',
            $shift === null ? null : "{$shift['name']} ({$shift['start']}-{$shift['end']})",
            $in['time'] ?? null, $in['location_name'] ?? null, $in['distance_m'] ?? null, $in['accuracy_m'] ?? null, $this->noteText($in),
            $out['time'] ?? null, $out['location_name'] ?? null, $out['distance_m'] ?? null, $this->noteText($out),
            implode(', ', array_map(fn (string $flag) => self::FLAG_LABELS[$flag] ?? $flag, $item['flags'])) ?: null,
            $recorder === null ? null : match ($recorder['type']) {
                'self' => 'Mandiri',
                'supervisor' => 'Atasan: '.$recorder['name'],
                default => 'Admin: '.$recorder['name'],
            },
        ];
    }

    private function noteText(?array $clock): ?string
    {
        $note = $clock['note'] ?? null;
        if ($note === null) {
            return null;
        }

        return $note['minutes'] > 0 ? "{$note['label']} {$note['minutes']} menit" : $note['label'];
    }
}
