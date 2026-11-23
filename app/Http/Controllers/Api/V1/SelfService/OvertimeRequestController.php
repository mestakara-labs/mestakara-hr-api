<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\Ability;
use App\Enums\EmploymentStatus;
use App\Enums\SelfServiceStatus;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\SelfServiceRequest;
use App\Services\Attendance\OvertimeCost;
use App\Services\Employee\EmployeeIdentity;
use App\Services\SelfService\OvertimeApprovalService;
use App\Support\ApiResponse;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * APPROVAL LEMBUR (desain v2 Bagian C, lembur.approval = Superadmin). Lembur dari aplikasi yang sudah disetujui atasan.
 *
 *   GET  /overtime-requests?date_from=&date_to=&status=&search=&sub_unit_id=&employment_status=&division_id=
 *        &work_group_id=&placement_object_id=&sort=&page=&per_page=
 *   GET  /overtime-requests/summary            (query sama, tanpa status)
 *   GET  /overtime-requests/{id}               item + calculation + timeline + adjustment
 *   POST /overtime-requests/{id}/calculate     { start, end } → hitung tanpa menyimpan
 *   POST /overtime-requests/{id}/approve       { start?, end?, adjustment_reason?, note_for_employee? }
 *                                              jam berbeda dari diajukan = penyesuaian (butuh lembur.sesuaikan)
 *   POST /overtime-requests/{id}/reject        { reason_code, reason, note_for_employee? }
 *   POST /overtime-requests/approve-bulk       { ids: [] } disetujui sesuai jam diajukan
 *
 * Angka biaya (hourly_rate, *_cost, calculation) hanya untuk pemilik upah.kelola; selain itu null.
 */
class OvertimeRequestController extends Controller
{
    public function __construct(private OvertimeApprovalService $approvals) {}

    /**
     * Daftar pengajuan lembur
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request, withStatus: true);
        $sort = (string) $request->input('sort', '-date');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $query = $this->approvals->query($filters)
            ->with([...OvertimeApprovalService::RELATIONS, ...EmployeeIdentity::relationsVia()])
            ->when(ltrim($sort, '-') === 'employee',
                fn ($query) => $query->orderBy(Employee::query()->select('name')->whereColumn('employees.id', 'self_service_requests.employee_id'), $direction),
                fn ($query) => $query->orderBy('start_date', $direction)->orderBy('start_time', $direction))
            ->orderBy('id');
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
    public function summary(Request $request): JsonResponse
    {
        $requests = $this->approvals->query($this->filters($request, withStatus: false))
            ->with([...OvertimeApprovalService::RELATIONS, ...EmployeeIdentity::relationsVia()])
            ->get();

        return ApiResponse::success($this->approvals->summary($requests, $this->withPay($request)), 'Ringkasan pengajuan lembur.');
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
     * Tanpa start/end = sesuai jam diajukan. Jam berbeda = penyesuaian: butuh lembur.sesuaikan (403) dan alasan.
     * 422: bukan pending_hr, periode dikunci, selesai melewati absen pulang, atau melewati batas jam per hari / minggu.
     */
    public function approve(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $this->approvals->ensureOvertime($selfServiceRequest);
        $input = $request->validate([
            'start' => ['nullable', 'date_format:H:i', 'required_with:end'],
            'end' => ['nullable', 'date_format:H:i', 'required_with:start'],
            'adjustment_reason' => ['nullable', 'string', 'max:1000'],
            'note_for_employee' => ['nullable', 'string', 'max:1000'],
        ]);
        $requestedStart = OvertimeApprovalService::time($selfServiceRequest->start_time);
        $requestedEnd = OvertimeApprovalService::time($selfServiceRequest->end_time);
        $adjusting = isset($input['start']) && ($input['start'] !== $requestedStart || $input['end'] !== $requestedEnd);
        abort_if($adjusting && ! $request->user()->hasAbility(Ability::OvertimeAdjust), 403, 'Anda tidak memiliki akses untuk menyesuaikan jam lembur.');

        $approved = $this->approvals->approve(
            $selfServiceRequest, $input['start'] ?? null, $input['end'] ?? null,
            $input['adjustment_reason'] ?? null, $input['note_for_employee'] ?? null, $request->user(),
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

    /** @return array<string, mixed> */
    private function filters(Request $request, bool $withStatus): array
    {
        $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::in([
                SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value,
                SelfServiceStatus::Approved->value, SelfServiceStatus::Rejected->value,
            ])],
            'search' => ['nullable', 'string', 'max:100'],
            'sub_unit_id' => ['nullable', 'string'],
            'employment_status' => ['nullable', Rule::in(EmploymentStatus::values())],
            'division_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'placement_object_id' => ['nullable', 'string'],
            'sort' => ['nullable', Rule::in(['date', '-date', 'employee', '-employee'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);

        $filters = $request->only(['date_from', 'date_to', 'search', 'sub_unit_id', 'employment_status', 'division_id', 'work_group_id', 'placement_object_id']);
        if ($withStatus) {
            $filters['status'] = $request->input('status');
        }

        return $filters;
    }

    private function withPay(Request $request): bool
    {
        return $request->user()->hasAbility(Ability::PayrollManage);
    }
}
