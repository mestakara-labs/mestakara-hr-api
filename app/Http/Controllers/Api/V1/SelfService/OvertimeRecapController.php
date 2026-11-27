<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\OvertimeRecapRequest;
use App\Models\Employee;
use App\Services\SelfService\OvertimeRecap;
use App\Support\ApiResponse;
use App\Support\Paginated;
use App\Support\TablePdf;
use App\Support\TableWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * REKAP LEMBUR (desain v2 Bagian D & N, lembur.rekap). Lembur yang dibayar Daftar Upah (overtime_entries, semua sumber),
 * rupiahnya = Daftar Upah (lihat OvertimeRecap).
 *
 *   GET /overtime-recap                     per karyawan (query: OvertimeRecapRequest); meta.totals seluruh hasil saringan
 *   GET /overtime-recap/summary             kartu + per sub unit / status karyawan / minggu + bulan sebelumnya
 *   GET /overtime-recap/export?format=xlsx|pdf&layout=per_employee|per_date&include_summary=1
 *   GET /overtime-recap/{employee}?date_from=&date_to=          rincian per tanggal + summary + yang masih menunggu
 *   GET /overtime-recap/{employee}/export?date_from=&date_to=&format=pdf|xlsx
 *
 * Bawaan rentang: bulan berjalan. Admin Sub Unit: sub unitnya (filter sub unit lain = 403).
 */
class OvertimeRecapController extends Controller
{
    private const SOURCE_LABELS = [
        'mobile' => 'Pengajuan Mobile', 'import_excel' => 'Unggah Lembur (Excel)', 'manual' => 'Input manual', 'rekomendasi_sistem' => 'Rekomendasi sistem (DW)',
    ];

    private const TYPE_LABELS = ['reguler' => 'Reguler', 'dw' => 'DW'];

    public function __construct(private OvertimeRecap $recap) {}

    /**
     * Rekap lembur per karyawan
     */
    public function index(OvertimeRecapRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $items = $this->recap->perEmployee($filters);

        return ApiResponse::success(
            Paginated::ofCollection($items, $request->input('per_page'), $request->input('page'), ['totals' => $this->recap->totals($items)]),
            'Rekap lembur.',
        );
    }

    /**
     * Ringkasan rekap lembur
     */
    public function summary(OvertimeRecapRequest $request): JsonResponse
    {
        return ApiResponse::success($this->recap->summary($request->filters()), 'Ringkasan rekap lembur.');
    }

    /**
     * Rincian lembur satu karyawan
     */
    public function show(OvertimeRecapRequest $request, Employee $employee): JsonResponse
    {
        return ApiResponse::success($this->recap->employee($employee, $request->filters()), 'Rincian lembur karyawan.');
    }

    /**
     * Ekspor rincian lembur satu karyawan (PDF / Excel)
     *
     * Bawaan PDF. Nama file di header Content-Disposition.
     */
    public function exportEmployee(OvertimeRecapRequest $request, Employee $employee): BinaryFileResponse
    {
        $filters = $request->filters();
        $detail = $this->recap->employee($employee, $filters);
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);
        $headers = ['Tanggal', 'Jenis', 'Sumber', 'Shift', 'Absen Pulang', 'Jam Diajukan', 'Jam Disetujui', 'Menit Diajukan', 'Menit Disetujui', 'Biaya',
            'Atasan', 'Disetujui Oleh', 'Disesuaikan'];
        $rows = array_map(fn (array $item) => [
            Carbon::parse($item['date'])->format('d-m-Y'),
            self::TYPE_LABELS[$item['overtime_type']] ?? $item['overtime_type'], self::SOURCE_LABELS[$item['source']] ?? $item['source'],
            $item['shift'] === null ? null : "{$item['shift']['name']} ({$item['shift']['start']}-{$item['shift']['end']})",
            $item['clock_out_at'],
            "{$item['requested']['start']}-{$item['requested']['end']}", "{$item['approved']['start']}-{$item['approved']['end']}",
            $item['requested']['duration_minutes'], $item['approved']['duration_minutes'], (int) $item['cost'],
            $item['supervisor']['name'] ?? null, $item['approved_by']['name'] ?? null, $item['is_adjusted'] ? 'Ya' : 'Tidak',
        ], $detail['items']);
        $summary = $detail['summary'];
        $rows[] = ['Total', null, null, null, null, null, null, $summary['requested_minutes'], $summary['approved_minutes'], $summary['total_cost'], null, null, null];

        $identity = $detail['employee'];
        $name = "Rekap Lembur {$employee->name} {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}";
        $note = implode(' · ', array_filter([
            $identity['name'], $identity['nik'] ? "NIK {$identity['nik']}" : null, $identity['sub_unit']['name'] ?? null,
            "Periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}",
            "{$summary['overtime_count']} lembur dibayar, {$summary['requested_count']} pengajuan",
        ]));

        return $request->input('format', 'pdf') === 'xlsx'
            ? TableWorkbook::download("{$name}.xlsx", 'Rekap Lembur Karyawan', $note, $headers, $rows)
            : TablePdf::download("{$name}.pdf", 'Rekap Lembur Karyawan', $note, $headers, $rows);
    }

    /**
     * Ekspor rekap lembur (Excel / PDF)
     *
     * Mengirim file, bukan JSON. Nama file di header Content-Disposition.
     */
    public function export(OvertimeRecapRequest $request): BinaryFileResponse
    {
        $filters = $request->filters();
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);
        $perDate = $request->input('layout') === 'per_date';

        if ($perDate) {
            $headers = ['Karyawan', 'NIK', 'No. Registrasi', 'Subunit', 'Tanggal', 'Jenis', 'Sumber', 'Jam Diajukan', 'Jam Disetujui', 'Menit Disetujui', 'Tarif/Jam', 'Biaya', 'Disesuaikan'];
            $rows = $this->recap->approvedRows($filters)->sortBy([['date', 'asc'], [fn ($a, $b) => strcmp($a['identity']['name'], $b['identity']['name'])]])
                ->map(fn (array $row) => [
                    $row['identity']['name'], $row['identity']['nik'], $row['identity']['registration_number'], $row['identity']['sub_unit']['name'] ?? null,
                    Carbon::parse($row['date'])->format('d-m-Y'),
                    self::TYPE_LABELS[$row['overtime_type']] ?? $row['overtime_type'], self::SOURCE_LABELS[$row['source']] ?? $row['source'],
                    "{$row['requested']['start']}-{$row['requested']['end']}", "{$row['approved']['start']}-{$row['approved']['end']}",
                    $row['approved_minutes'], $row['hourly_rate'], $row['cost'], $row['is_adjusted'] ? 'Ya' : 'Tidak',
                ])->values()->all();
        } else {
            $headers = ['Karyawan', 'NIK', 'No. Registrasi', 'Status Karyawan', 'Jabatan', 'Subunit', 'Objek Penempatan', 'Jumlah Lembur',
                'Menit Diajukan', 'Menit Disetujui', 'Selisih Menit', 'Tarif/Jam', 'Total Biaya', 'Status Daftar Upah'];
            $statusLabels = ['included' => 'Masuk Daftar Upah', 'not_included' => 'Belum Masuk', 'locked' => 'Periode Dikunci'];
            $rows = $this->recap->perEmployee($filters)->map(fn (array $item) => [
                $item['employee']['name'], $item['employee']['nik'], $item['employee']['registration_number'], $item['employee']['employment_status'],
                $item['employee']['position_title'], $item['employee']['sub_unit']['name'] ?? null, $item['employee']['placement_object_name'],
                $item['overtime_count'], $item['requested_minutes'], $item['approved_minutes'], $item['difference_minutes'],
                $item['hourly_rate'], $item['total_cost'], $statusLabels[$item['payroll_status']],
            ])->all();
        }

        $name = "Rekap Lembur {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}";
        $note = "Periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}".($perDate ? ' (per tanggal)' : ' (per karyawan)');

        $sections = $request->boolean('include_summary') ? $this->summarySections($filters) : [];

        return $request->input('format') === 'pdf'
            ? TablePdf::download("{$name}.pdf", 'Rekap Lembur', $note, $headers, $rows, $sections)
            : TableWorkbook::download("{$name}.xlsx", 'Rekap Lembur', $note, $headers, $rows, $sections);
    }

    /**
     * Bagian ringkasan ekspor: per subunit & per status karyawan.
     *
     * @return list<array{title: string, headers: list<string>, rows: list<list<string|int|null>>}>
     */
    private function summarySections(array $filters): array
    {
        $summary = $this->recap->summary($filters);
        $total = ['Total', $summary['overtime_count'], $summary['total_minutes'], $summary['total_cost']];

        return [
            [
                'title' => 'Ringkasan per Subunit',
                'headers' => ['Subunit', 'Menit Disetujui', 'Total Biaya'],
                'rows' => [
                    ...array_map(fn (array $row) => [$row['name'] ?? '-', $row['minutes'], $row['cost']], $summary['cost_by_sub_unit']),
                    ['Total', $summary['total_minutes'], $summary['total_cost']],
                ],
            ],
            [
                'title' => 'Ringkasan per Status Karyawan',
                'headers' => ['Status Karyawan', 'Jumlah Lembur', 'Menit Disetujui', 'Total Biaya'],
                'rows' => [
                    ...array_map(fn (array $row) => [$row['name'], $row['count'], $row['minutes'], $row['cost']], $summary['cost_by_employment_status']),
                    $total,
                ],
            ],
        ];
    }
}
