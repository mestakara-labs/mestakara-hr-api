<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\SelfService\OvertimeRecap;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use App\Support\SubUnitAccess;
use App\Support\TablePdf;
use App\Support\TableWorkbook;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * REKAP LEMBUR (desain v2 Bagian D, lembur.rekap). Hanya lembur DISETUJUI dari Approval Lembur.
 *
 *   GET /overtime-recap?date_from=&date_to=&search=&sub_unit_id=&employment_status=&division_id=&work_group_id=
 *       &placement_object_id=&sort=&page=&per_page=        per karyawan; meta.totals untuk seluruh hasil saringan
 *   GET /overtime-recap/summary                             kartu + per sub unit + per minggu + periode sebelumnya
 *   GET /overtime-recap/export?format=xlsx|pdf&layout=per_employee|per_date
 *   GET /overtime-recap/{employee}?date_from=&date_to=      rincian per tanggal + yang masih menunggu
 *
 * Bawaan rentang: bulan berjalan. Admin Sub Unit: sub unitnya (filter sub unit lain = 403).
 */
class OvertimeRecapController extends Controller
{
    public function __construct(private OvertimeRecap $recap) {}

    /**
     * Rekap lembur per karyawan
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $items = $this->recap->perEmployee($filters);

        return ApiResponse::success(
            Paginated::ofCollection($items, $request->input('per_page'), $request->input('page'), ['totals' => $this->recap->totals($items)]),
            'Rekap lembur.',
        );
    }

    /**
     * Ringkasan rekap lembur
     */
    public function summary(Request $request): JsonResponse
    {
        return ApiResponse::success($this->recap->summary($this->filters($request)), 'Ringkasan rekap lembur.');
    }

    /**
     * Rincian lembur satu karyawan
     */
    public function show(Request $request, Employee $employee): JsonResponse
    {
        $filters = $this->filters($request);

        return ApiResponse::success($this->recap->employee($employee, $filters), 'Rincian lembur karyawan.');
    }

    /**
     * Ekspor rekap lembur (Excel / PDF)
     *
     * Mengirim file, bukan JSON. Nama file di header Content-Disposition.
     */
    public function export(Request $request): BinaryFileResponse|Response
    {
        $request->validate([
            'format' => ['nullable', Rule::in(['xlsx', 'pdf'])],
            'layout' => ['nullable', Rule::in(['per_employee', 'per_date'])],
        ]);
        $filters = $this->filters($request);
        $from = Carbon::parse($filters['date_from']);
        $to = Carbon::parse($filters['date_to']);
        $perDate = $request->input('layout') === 'per_date';

        if ($perDate) {
            $headers = ['Karyawan', 'NIK', 'No. Registrasi', 'Subunit', 'Tanggal', 'Jam Diajukan', 'Jam Disetujui', 'Menit Disetujui', 'Tarif/Jam', 'Biaya', 'Disesuaikan'];
            $rows = $this->recap->approvedRows($filters)->sortBy([['date', 'asc'], [fn ($a, $b) => strcmp($a['identity']['name'], $b['identity']['name'])]])
                ->map(fn (array $row) => [
                    $row['identity']['name'], $row['identity']['nik'], $row['identity']['registration_number'], $row['identity']['sub_unit']['name'] ?? null,
                    Carbon::parse($row['date'])->format('d-m-Y'),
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

        return $request->input('format') === 'pdf'
            ? TablePdf::download("{$name}.pdf", 'Rekap Lembur', $note, $headers, $rows)
            : TableWorkbook::download("{$name}.xlsx", 'Rekap Lembur', $note, $headers, $rows);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from', function (string $attribute, mixed $value, Closure $fail) use ($request) {
                if ($request->filled('date_from') && strtotime((string) $value) - strtotime((string) $request->input('date_from')) > 366 * 86400) {
                    $fail('Rentang tanggal maksimal 1 tahun');
                }
            }],
            'search' => ['nullable', 'string', 'max:100'],
            'sub_unit_id' => ['nullable', 'string'],
            'employment_status' => ['nullable', Rule::in(EmploymentStatus::values())],
            'division_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'placement_object_id' => ['nullable', 'string'],
            'sort' => ['nullable', Rule::in(['employee', '-employee', 'total_cost', '-total_cost', 'approved_minutes', '-approved_minutes', 'overtime_count', '-overtime_count'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);
        if ($request->filled('sub_unit_id')) {
            app(SubUnitAccess::class)->ensureSubUnit($request->input('sub_unit_id'));
        }
        $month = LocalTime::today();

        return [
            ...$request->only(['search', 'sub_unit_id', 'employment_status', 'division_id', 'work_group_id', 'placement_object_id', 'sort']),
            'date_from' => $request->input('date_from') ?? $month->copy()->startOfMonth()->toDateString(),
            'date_to' => $request->input('date_to') ?? $month->copy()->endOfMonth()->toDateString(),
        ];
    }
}
