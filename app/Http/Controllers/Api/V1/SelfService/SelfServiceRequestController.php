<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Controller;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Services\FileStorage;
use App\Services\SelfService\SelfServicePresenter;
use App\Services\SelfService\SelfServiceService;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * VERIFIKASI PENGAJUAN (Bagian F4, pengajuan.verifikasi = Admin SDM).
 *
 *   GET  /self-service-requests?type=&status=&sub_unit_id=&period=&search=&page=   meta.counts.by_type & by_status
 *   GET  /self-service-requests/summary?period=
 *   GET  /self-service-requests/{id}
 *   GET  /self-service-requests/{id}/attachments/{file}
 *   POST /self-service-requests/{id}/verify          { note? }                       hanya pending_hr
 *   POST /self-service-requests/verify-bulk          { ids: [] } → { verified: [id], failed: [{id, message}] }
 *   POST /self-service-requests/{id}/reject          { reason_code, reason, note_for_employee? }
 */
class SelfServiceRequestController extends Controller
{
    public const REJECT_REASONS = ['team_short', 'attachment_invalid', 'too_late', 'other'];

    public function __construct(private SelfServicePresenter $presenter, private SelfServiceService $service) {}

    /**
     * Daftar pengajuan
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', Rule::in(SelfServiceType::values())],
            'status' => ['nullable', Rule::in(SelfServiceStatus::values())],
            'sub_unit_id' => ['nullable', 'string'],
            'period' => ['nullable', 'date_format:Y-m'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);
        $base = $this->filtered($request);
        $counts = [
            'by_type' => [
                'all' => (clone $base)->when($request->input('status'), fn (Builder $query, string $status) => $query->where('status', $status))->count(),
                ...collect(SelfServiceType::cases())->mapWithKeys(fn (SelfServiceType $type) => [
                    $type->value => (clone $base)->where('type', $type)->when($request->input('status'), fn (Builder $query, string $status) => $query->where('status', $status))->count(),
                ])->all(),
            ],
            'by_status' => collect(SelfServiceStatus::cases())->mapWithKeys(fn (SelfServiceStatus $status) => [
                $status->value => (clone $base)->where('status', $status)->when($request->input('type'), fn (Builder $query, string $type) => $query->where('type', $type))->count(),
            ])->all(),
        ];

        $query = $base
            ->when($request->input('type'), fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($request->input('status'), fn (Builder $query, string $status) => $query->where('status', $status))
            ->with(SelfServicePresenter::RELATIONS)
            ->orderByRaw("CASE WHEN status = 'pending_hr' THEN 0 WHEN status = 'pending_supervisor' THEN 1 ELSE 2 END")
            ->orderByDesc('submitted_at');

        return ApiResponse::success(
            Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (SelfServiceRequest $item) => $this->presenter->webItem($item), ['counts' => $counts]),
            'Daftar pengajuan.',
        );
    }

    /**
     * Ringkasan pengajuan
     */
    public function summary(Request $request): JsonResponse
    {
        $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
        $month = Carbon::parse(($request->input('period') ?? LocalTime::today()->format('Y-m')).'-01');
        [$from, $to] = [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()->endOfDay()];
        $overdueBefore = now()->subDays(SelfServiceSetting::current()->supervisor_reminder_days);
        $decidedIn = fn (string $column) => SelfServiceRequest::query()->whereBetween($column, [$from, $to]);

        $rejectedBySupervisor = $decidedIn('supervisor_decided_at')->where('supervisor_decision', 'rejected')->count();
        $rejectedByHr = $decidedIn('hr_decided_at')->where('status', SelfServiceStatus::Rejected)->count();

        return ApiResponse::success([
            'period' => $month->format('Y-m'),
            'pending_hr' => SelfServiceRequest::query()->where('status', SelfServiceStatus::PendingHr)->count(),
            'pending_supervisor' => SelfServiceRequest::query()->where('status', SelfServiceStatus::PendingSupervisor)->count(),
            'pending_supervisor_overdue' => SelfServiceRequest::query()->where('status', SelfServiceStatus::PendingSupervisor)->where('submitted_at', '<=', $overdueBefore)->count(),
            'approved_this_month' => $decidedIn('hr_decided_at')->where('status', SelfServiceStatus::Approved)->count(),
            'rejected_this_month' => ['total' => $rejectedBySupervisor + $rejectedByHr, 'by_supervisor' => $rejectedBySupervisor, 'by_hr' => $rejectedByHr],
        ], 'Ringkasan pengajuan.');
    }

    /**
     * Detail pengajuan
     */
    public function show(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        return ApiResponse::success($this->presenter->webDetail($selfServiceRequest, $request->user()), 'Detail pengajuan.');
    }

    /**
     * Lampiran pengajuan
     */
    public function attachment(SelfServiceRequest $selfServiceRequest, string $file, FileStorage $files): StreamedResponse
    {
        $attachment = $selfServiceRequest->files()->find($file);
        abort_if($attachment === null, 404, 'Lampiran tidak ditemukan.');

        return $files->respond($attachment);
    }

    /**
     * Verifikasi pengajuan
     *
     * Izin/cuti mengisi absensi, lembur membuat baris lembur (sumber mobile), dinas luar menandai absen valid.
     * 422 bila bukan pending_hr atau periode upah sudah dikunci.
     */
    public function verify(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $verified = $this->service->verify($selfServiceRequest, $request->input('note'));

        return ApiResponse::success($this->presenter->webDetail($verified->refresh(), $request->user()), 'Pengajuan berhasil diverifikasi.');
    }

    /**
     * Verifikasi massal
     */
    public function verifyBulk(Request $request): JsonResponse
    {
        $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['string'], 'note' => ['nullable', 'string', 'max:1000']]);
        $verified = [];
        $failed = [];
        foreach (array_values(array_unique($request->input('ids'))) as $id) {
            $item = SelfServiceRequest::query()->find($id);
            if ($item === null) {
                $failed[] = ['id' => $id, 'message' => 'Pengajuan tidak ditemukan'];

                continue;
            }
            try {
                $this->service->verify($item, $request->input('note'));
                $verified[] = $id;
            } catch (ValidationException $exception) {
                $failed[] = ['id' => $id, 'message' => (string) collect($exception->errors())->flatten()->first()];
            }
        }

        return ApiResponse::success(['verified' => $verified, 'failed' => $failed], count($verified).' pengajuan diverifikasi.');
    }

    /**
     * Tolak pengajuan
     */
    public function reject(Request $request, SelfServiceRequest $selfServiceRequest): JsonResponse
    {
        $input = $request->validate([
            'reason_code' => ['required', Rule::in(self::REJECT_REASONS)],
            'reason' => ['required', 'string', 'max:1000'],
            'note_for_employee' => ['nullable', 'string', 'max:1000'],
        ], ['reason.required' => 'Alasan penolakan wajib diisi']);

        $rejected = $this->service->reject($selfServiceRequest, $input['reason_code'], $input['reason'], $input['note_for_employee'] ?? null);

        return ApiResponse::success($this->presenter->webDetail($rejected->refresh(), $request->user()), 'Pengajuan ditolak.');
    }

    /** @return Builder<SelfServiceRequest> */
    private function filtered(Request $request): Builder
    {
        $search = trim((string) $request->input('search'));
        $period = $request->input('period');

        return SelfServiceRequest::query()
            ->when($period, fn (Builder $query) => $query->whereDateBetween('start_date', "{$period}-01", Carbon::parse("{$period}-01")->endOfMonth()->toDateString()))
            ->when($request->input('sub_unit_id'), fn (Builder $query, string $subUnitId) => $query->whereExists(fn (QueryBuilder $assignment) => $assignment
                ->select(DB::raw(1))
                ->from('position_assignments')
                ->whereColumn('position_assignments.employee_id', 'self_service_requests.employee_id')
                ->where('position_assignments.sub_unit_id', $subUnitId)
                ->whereColumn('position_assignments.start_date', '<=', 'self_service_requests.start_date')
                ->where(fn (QueryBuilder $end) => $end->whereNull('position_assignments.end_date')
                    ->orWhereColumn('position_assignments.end_date', '>=', 'self_service_requests.start_date'))))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('employee', fn (Builder $employee) => $employee
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhere('nik', 'like', "%{$search}%")
                    ->orWhere('registration_number', 'like', "%{$search}%"))));
    }
}
