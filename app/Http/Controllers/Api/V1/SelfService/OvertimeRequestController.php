<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\Ability;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\OvertimeRequestListRequest;
use App\Models\SelfServiceRequest;
use App\Services\Attendance\OvertimeCost;
use App\Services\Employee\EmployeeIdentity;
use App\Services\SelfService\OvertimeApprovalService;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use App\Support\TableWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * APPROVAL LEMBUR (desain v2 Bagian C, lembur.approval = Superadmin). Lembur dari aplikasi yang sudah disetujui atasan.
 *
 *   GET  /overtime-requests                    saringan & sort: lihat OvertimeRequestListRequest (bawaan -submitted_at)
 *   GET  /overtime-requests/summary            (query sama, tanpa status) + adjusted
 *   GET  /overtime-requests/export             Excel 26 kolom, saringan & urutan sama dengan daftar
 *   GET  /overtime-requests/{id}               item + calculation + timeline + adjustment
 *   POST /overtime-requests/{id}/calculate     { start, end } → hitung tanpa menyimpan
 *   POST /overtime-requests/{id}/approve       { start?, end?, description?, adjustment_reason?, note_for_employee? }
 *                                              jam berbeda dari diajukan = penyesuaian (butuh lembur.sesuaikan)
 *   POST /overtime-requests/{id}/reject        { reason_code, reason, note_for_employee? }
 *   POST /overtime-requests/approve-bulk       { ids: [] } disetujui sesuai jam diajukan
 *   POST /overtime-requests/reject-bulk        { ids: [], reason_code, reason, note_for_employee? } → { rejected, failed }
 *
 * Angka biaya (hourly_rate, *_cost, calculation) hanya untuk pemilik upah.kelola; selain itu null.
 */
class OvertimeRequestController extends Controller
{
    public function __construct(private OvertimeApprovalService $approvals) {}

    private const EXPORT_HEADERS = [
        'Karyawan', 'NIK', 'No. Registrasi', 'Status Karyawan', 'Jabatan', 'Bidang', 'Subunit', 'Objek Penempatan', 'Regu',
        'Tanggal', 'Diajukan', 'Mulai Diajukan', 'Selesai Diajukan', 'Durasi Diajukan (menit)', 'Mulai Disetujui', 'Selesai Disetujui',
        'Durasi Disetujui (menit)', 'Absen Pulang', 'Tarif Dasar/Jam', 'Biaya Diajukan', 'Biaya Disetujui', 'Selisih', 'Alasan Lembur',
        'Atasan', 'Keputusan Atasan', 'Status',
    ];

    private const STATUS_LABELS = [
        'pending_supervisor' => 'Menunggu Atasan', 'pending_hr' => 'Menunggu Persetujuan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak',
    ];

    /**
     * Daftar pengajuan lembur
     */
    public function index(OvertimeRequestListRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $query = $this->approvals->sorted($this->approvals->query($filters), $filters['sort'])
            ->with([...OvertimeApprovalService::RELATIONS, ...EmployeeIdentity::relationsVia()]);
        $cost = OvertimeCost::make();
        $withPay = $this->withPay($request);

        return ApiResponse::success(
            Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (SelfServiceRequest $item) => $this->approvals->item($item, $withPay, $cost)),
            'Daftar pengajuan lembur.',
        );
    }

    /**
     * Ringkasan pengajuan lembur
     */
    public function summary(OvertimeRequestListRequest $request): JsonResponse
    {
        $requests = $this->approvals->query($request->filters(withStatus: false))
            ->with([...OvertimeApprovalService::RELATIONS, ...EmployeeIdentity::relationsVia()])
            ->get();

        return ApiResponse::success($this->approvals->summary($requests, $this->withPay($request)), 'Ringkasan pengajuan lembur.');
    }

    /**
     * Ekspor Approval Lembur (Excel)
     *
     * Saringan & urutan sama dengan daftar, tanpa halaman. Kolom biaya kosong tanpa upah.kelola.
     */
    public function export(OvertimeRequestListRequest $request): BinaryFileResponse
    {
        $filters = $request->filters();
        $withPay = $this->withPay($request);
        $cost = OvertimeCost::make();
        $items = $this->approvals->sorted($this->approvals->query($filters), $filters['sort'])
            ->with([...OvertimeApprovalService::RELATIONS, ...EmployeeIdentity::relationsVia()])
            ->get();
        $rows = $items->map(fn (SelfServiceRequest $item) => $this->exportRow($this->approvals->item($item, $withPay, $cost), $item))->all();
        $dates = $items->map(fn (SelfServiceRequest $item) => $item->start_date->toDateString());
        $from = Carbon::parse($filters['date_from'] ?? $dates->min() ?? LocalTime::today()->toDateString());
        $to = Carbon::parse($filters['date_to'] ?? $dates->max() ?? LocalTime::today()->toDateString());

        return TableWorkbook::download(
            "Approval Lembur {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}.xlsx",
            'Approval Lembur',
            "Periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}",
            self::EXPORT_HEADERS,
            $rows,
        );
    }

    /**
     * Detail pengajuan lembur
     */
    public function show(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $this->approvals->ensureOvertime($selfServiceRequest);

        return ApiResponse::success($this->approvals->detail($selfServiceRequest, $this->withPay($request)), 'Detail pengajuan lembur.');
    }

    /**
     * Hitung lembur yang disesuaikan (tanpa menyimpan)
     *
     * 422 bila jam selesai melewati absen pulang atau mulai ≥ selesai.
     */
    public function calculate(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $this->approvals->ensureOvertime($selfServiceRequest);
        $input = $request->validate([
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i'],
        ]);

        return ApiResponse::success(
            $this->approvals->calculate($selfServiceRequest, $input['start'], $input['end'], $this->withPay($request)),
            'Perhitungan lembur.',
        );
    }

    /**
     * Setujui lembur
     *
     * Tanpa start/end = sesuai jam diajukan. Jam / uraian (description) berbeda = penyesuaian: butuh lembur.sesuaikan (403) dan alasan.
     * 422: bukan pending_hr, periode dikunci, selesai melewati absen pulang, atau melewati batas jam per hari / minggu.
     */
    public function approve(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $this->approvals->ensureOvertime($selfServiceRequest);
        $input = $request->validate([
            'start' => ['nullable', 'date_format:H:i', 'required_with:end'],
            'end' => ['nullable', 'date_format:H:i', 'required_with:start'],
            'description' => ['nullable', 'string', 'max:1000'],
            'adjustment_reason' => ['nullable', 'string', 'max:1000'],
            'note_for_employee' => ['nullable', 'string', 'max:1000'],
        ]);
        $requestedStart = OvertimeApprovalService::time($selfServiceRequest->start_time);
        $requestedEnd = OvertimeApprovalService::time($selfServiceRequest->end_time);
        $adjusting = (isset($input['start']) && ($input['start'] !== $requestedStart || $input['end'] !== $requestedEnd))
            || (filled($input['description'] ?? null) && trim($input['description']) !== trim((string) $selfServiceRequest->reason));
        abort_if($adjusting && ! $request->user()->hasAbility(Ability::OvertimeAdjust), 403, 'Anda tidak memiliki akses untuk menyesuaikan jam lembur.');

        $approved = $this->approvals->approve(
            $selfServiceRequest, $input['start'] ?? null, $input['end'] ?? null,
            $input['adjustment_reason'] ?? null, $input['note_for_employee'] ?? null, $request->user(), $input['description'] ?? null,
        );

        return ApiResponse::success($this->approvals->detail($approved->refresh(), $this->withPay($request)), 'Lembur disetujui.');
    }

    /**
     * Tolak lembur
     */
    public function reject(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $this->approvals->ensureOvertime($selfServiceRequest);
        $input = $request->validate([
            'reason_code' => ['required', Rule::in(OvertimeApprovalService::REJECT_REASONS)],
            'reason' => ['required', 'string', 'max:1000'],
            'note_for_employee' => ['nullable', 'string', 'max:1000'],
        ], ['reason.required' => 'Alasan penolakan wajib diisi']);

        $rejected = $this->approvals->reject($selfServiceRequest, $input['reason_code'], $input['reason'], $input['note_for_employee'] ?? null);

        return ApiResponse::success($this->approvals->detail($rejected->refresh(), $this->withPay($request)), 'Lembur ditolak.');
    }

    /**
     * Setujui lembur massal
     *
     * Disetujui sesuai jam diajukan; yang gagal dilaporkan per id.
     */
    public function approveBulk(Request $request): JsonResponse
    {
        $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['string']]);
        $withPay = $this->withPay($request);
        $approved = [];
        $failed = [];
        $totals = ['count' => 0, 'minutes' => 0, 'cost' => $withPay ? 0 : null];

        foreach (array_values(array_unique($request->input('ids'))) as $id) {
            $item = SelfServiceRequest::query()->whereKey($id)->where('type', 'overtime')->first();
            if ($item === null) {
                $failed[] = ['id' => $id, 'message' => 'Pengajuan lembur tidak ditemukan'];

                continue;
            }
            try {
                $done = $this->approvals->approve($item, null, null, null, null, $request->user())->refresh();
                $approved[] = ['id' => $id, 'cost' => $withPay ? $done->approved_cost : null];
                $totals['count']++;
                $totals['minutes'] += $this->approvals->approvedMinutes($done);
                if ($withPay) {
                    $totals['cost'] += (int) $done->approved_cost;
                }
            } catch (ValidationException $exception) {
                $failed[] = ['id' => $id, 'message' => (string) collect($exception->errors())->flatten()->first()];
            }
        }

        return ApiResponse::success(['approved' => $approved, 'failed' => $failed, 'totals' => $totals], count($approved).' lembur disetujui.');
    }

    /**
     * Tolak lembur massal
     *
     * Aturan sama dengan tolak satuan (hanya pending_hr); yang gagal dilaporkan per id.
     */
    public function rejectBulk(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string'],
            'reason_code' => ['required', Rule::in(OvertimeApprovalService::REJECT_REASONS)],
            'reason' => ['required', 'string', 'max:1000'],
            'note_for_employee' => ['nullable', 'string', 'max:1000'],
        ], ['reason.required' => 'Alasan penolakan wajib diisi']);
        $rejected = [];
        $failed = [];

        foreach (array_values(array_unique($input['ids'])) as $id) {
            $item = SelfServiceRequest::query()->whereKey($id)->where('type', 'overtime')->first();
            if ($item === null) {
                $failed[] = ['id' => $id, 'message' => 'Pengajuan lembur tidak ditemukan'];

                continue;
            }
            try {
                $this->approvals->reject($item, $input['reason_code'], $input['reason'], $input['note_for_employee'] ?? null);
                $rejected[] = ['id' => $id];
            } catch (ValidationException $exception) {
                $failed[] = ['id' => $id, 'message' => (string) collect($exception->errors())->flatten()->first()];
            }
        }

        return ApiResponse::success(['rejected' => $rejected, 'failed' => $failed], count($rejected).' lembur ditolak.');
    }

    /**
     * @param  array<string, mixed>  $row  item daftar
     * @return list<string|int|null>
     */
    private function exportRow(array $row, SelfServiceRequest $item): array
    {
        $employee = $row['employee'];
        $approved = $row['approved'];
        $supervisor = $row['supervisor'];

        return [
            $employee['name'], $employee['nik'], $employee['registration_number'], $employee['employment_status'],
            $employee['position_title'], $employee['division_name'], $employee['sub_unit']['name'] ?? null,
            $employee['placement_object_name'], $employee['work_group_name'],
            Carbon::parse($row['date'])->format('d-m-Y'),
            $item->submitted_at === null ? null : LocalTime::wallClockOf($item->submitted_at)->format('d-m-Y H:i'),
            $row['requested']['start'], $row['requested']['end'], $row['requested']['duration_minutes'],
            $approved['start'] ?? null, $approved['end'] ?? null, $approved['duration_minutes'] ?? null,
            $row['clock_out_at'],
            $row['hourly_rate'], $row['requested_cost'], $row['approved_cost'], $row['cost_difference'],
            $row['reason'],
            $supervisor['name'] ?? null,
            match ($supervisor['decision'] ?? null) {
                'approved' => 'Disetujui',
                'rejected' => 'Ditolak',
                default => 'Menunggu',
            },
            self::STATUS_LABELS[$row['status']] ?? $row['status'],
        ];
    }

    private function withPay(Request $request): bool
    {
        return $request->user()->hasAbility(Ability::PayrollManage);
    }
}
