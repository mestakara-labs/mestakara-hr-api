<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Controller;
use App\Models\SelfServiceRequest;
use App\Models\User;
use App\Services\FileStorage;
use App\Services\Mobile\MobileCapabilities;
use App\Services\Mobile\SupervisorTree;
use App\Services\SelfService\SelfServicePresenter;
use App\Services\SelfService\SelfServiceService;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Persetujuan atasan di aplikasi (tahap 2, mock_approval.dart). Atasan = seluruh leluhur lewat relasi jabatan pada
 * TANGGAL pengajuan (naik satu level bila penugasan atasan berakhir). Tanpa saldo cuti (leave_balance_* tidak dikirim).
 *
 *   GET  /mobile/approvals?status=pending|approved|rejected|all     { summary, items }
 *   GET  /mobile/approvals/{id}                                     item + team_availability, team_note, leave_accumulation
 *   POST /mobile/approvals/{id}/decision    { decision: approve|reject, reason, note }
 *   POST /mobile/approvals/decide-bulk      { ids: [], decision, reason, note } → { decided, failed }
 *
 * Lembur: yang memutuskan atasan LANGSUNG pengaju (Mandor yang mengajukan), bukan atasan karyawan lain.
 *   GET  /mobile/approvals/{id}/attachments/{file}                  lampiran
 */
class MobileApprovalController extends Controller
{
    public function __construct(private SelfServicePresenter $presenter, private SelfServiceService $service) {}

    /**
     * Daftar pengajuan bawahan
     */
    public function index(Request $request, MobileCapabilities $capabilities, SupervisorTree $tree): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:pending,approved,rejected,all']]);
        $user = $this->approver($request, $capabilities);
        $all = $this->visible($user, $tree);
        $status = $request->input('status') ?? 'pending';
        $month = LocalTime::today()->format('Y-m');
        $decidedThisMonth = fn (string $decision) => $all->filter(fn (SelfServiceRequest $item) => $item->supervisor_decision === $decision
            && $item->supervisor_decided_at !== null && LocalTime::wallClockOf($item->supervisor_decided_at)->format('Y-m') === $month)->count();
        $pending = $all->where('status', SelfServiceStatus::PendingSupervisor);
        $today = LocalTime::today()->toDateString();

        return MobileResponse::ok([
            'summary' => [
                'pending' => $pending->count(),
                'pending_leave' => $pending->where('type', SelfServiceType::Leave)->count(),
                'pending_permit' => $pending->where('type', SelfServiceType::Permit)->count(),
                'pending_overtime' => $pending->where('type', SelfServiceType::Overtime)->count(),
                'pending_field_duty' => $pending->where('type', SelfServiceType::FieldDuty)->count(),
                'approved_this_month' => $decidedThisMonth('approved'),
                'rejected_this_month' => $decidedThisMonth('rejected'),
                'team_on_leave_today' => $all->filter(fn (SelfServiceRequest $item) => in_array($item->type, [SelfServiceType::Leave, SelfServiceType::Permit], true)
                    && $item->all_day && $item->status === SelfServiceStatus::Approved
                    && $item->start_date->toDateString() <= $today && $item->end_date->toDateString() >= $today)->count(),
            ],
            'items' => $all
                ->filter(fn (SelfServiceRequest $item) => $status === 'all' || SelfServicePresenter::supervisorStatus($item) === $status)
                ->map(fn (SelfServiceRequest $item) => $this->presenter->approval($item))
                ->values(),
        ]);
    }

    /**
     * Detail pengajuan bawahan
     */
    public function show(Request $request, string $id, MobileCapabilities $capabilities): JsonResponse
    {
        $user = $this->approver($request, $capabilities);

        return MobileResponse::ok($this->presenter->approval($this->find($user, $id), true));
    }

    /**
     * Setujui / tolak
     *
     * Penolakan wajib alasan. Disetujui → diteruskan ke Superadmin.
     */
    public function decide(Request $request, string $id, MobileCapabilities $capabilities): JsonResponse
    {
        $user = $this->approver($request, $capabilities);
        $input = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $decided = $this->service->decideAsSupervisor($user, $this->find($user, $id), $input['decision'], $input['reason'] ?? null, $input['note'] ?? null);

        return MobileResponse::ok($this->presenter->approval($decided->refresh(), true));
    }

    /**
     * Setujui / tolak sekaligus
     *
     * Mis. semua baris satu kiriman lembur (request.overtime.batch_id). Yang gagal (sudah diputuskan, tidak ditemukan)
     * dilaporkan per id; yang lain tetap diproses. Hasil: { decided: [id], failed: [{ id, code, message }] }.
     */
    public function decideBulk(Request $request, MobileCapabilities $capabilities): JsonResponse
    {
        $user = $this->approver($request, $capabilities);
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['string'],
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($input['decision'] === 'reject' && trim((string) ($input['reason'] ?? '')) === '') {
            throw new MobileException(422, 'Alasan penolakan wajib diisi.', 'validation_failed');
        }

        $decided = [];
        $failed = [];
        foreach (array_unique($input['ids']) as $id) {
            try {
                $this->service->decideAsSupervisor($user, $this->find($user, $id), $input['decision'], $input['reason'] ?? null, $input['note'] ?? null);
                $decided[] = $id;
            } catch (MobileException $exception) {
                $failed[] = ['id' => $id, 'code' => $exception->errorCode, 'message' => $exception->getMessage()];
            }
        }

        return MobileResponse::ok(['decided' => $decided, 'failed' => $failed]);
    }

    /**
     * Lampiran pengajuan
     */
    public function attachment(Request $request, string $id, string $file, MobileCapabilities $capabilities, FileStorage $files): StreamedResponse
    {
        $user = $this->approver($request, $capabilities);
        $attachment = $this->find($user, $id)->files()->find($file) ?? throw new MobileException(404, 'Lampiran tidak ditemukan.', 'not_found');

        return $files->respond($attachment);
    }

    private function approver(Request $request, MobileCapabilities $capabilities): User
    {
        $user = $request->user();
        if (! $capabilities->of($user->employee)['approve']) {
            throw new MobileException(403, 'Anda tidak memiliki wewenang persetujuan.', 'not_approver');
        }

        return $user;
    }

    private function find(User $user, string $id): SelfServiceRequest
    {
        $item = SelfServiceRequest::query()->find($id);
        if ($item === null || $item->status === SelfServiceStatus::Cancelled || ! $this->service->isApprover($user, $item)) {
            throw new MobileException(404, 'Pengajuan tidak ditemukan.', 'not_found');
        }

        return $item;
    }

    /**
     * Pengajuan bawahan yang boleh diputuskan akun ini: yang masih menunggu + yang diputuskan 90 hari terakhir.
     *
     * @return Collection<int, SelfServiceRequest>
     */
    private function visible(User $user, SupervisorTree $tree): Collection
    {
        $candidates = $tree->subordinateIdsOf($user->employee_id, LocalTime::today());

        return SelfServiceRequest::query()
            ->with(SelfServicePresenter::RELATIONS)
            ->where('status', '!=', SelfServiceStatus::Cancelled->value)
            ->where(fn ($query) => $query
                ->where('status', SelfServiceStatus::PendingSupervisor->value)
                ->orWhere('submitted_at', '>=', now()->subDays(90)))
            ->when($candidates !== [], fn ($query) => $query->whereIn('employee_id', $candidates), fn ($query) => $query->whereRaw('1 = 0'))
            ->orderByDesc('submitted_at')
            ->get()
            ->filter(fn (SelfServiceRequest $item) => $this->service->isApprover($user, $item))
            ->values();
    }
}
