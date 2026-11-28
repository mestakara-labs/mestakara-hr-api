<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\SelfServiceRequestListRequest;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Services\FileStorage;
use App\Services\SelfService\SelfServicePresenter;
use App\Services\SelfService\SelfServiceRequestQuery;
use App\Services\SelfService\SelfServiceService;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use App\Support\TableWorkbook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * VERIFIKASI PENGAJUAN (Bagian F4, pengajuan.verifikasi = Admin SDM).
 *
 *   GET  /leave-requests          saringan & sort: lihat SelfServiceRequestListRequest; meta.counts.by_type & by_status
 *   GET  /leave-requests/summary  saringan sama (tanpa jenis/status) + flow (kartu Alur Approval)
 *   GET  /leave-requests/export   Excel 18 kolom, saringan & sort sama dengan daftar (tanpa halaman)
 *   GET  /leave-requests/{id}
 *   GET  /leave-requests/{id}/attachments/{file}
 *   POST /leave-requests/{id}/verify          { note? }                       hanya pending_hr
 *   POST /leave-requests/verify-bulk          { ids: [] } → { approved: [{id}], verified: [id], failed: [{id, message}] }
 *
 * Desain v2: lembur (type=overtime) TIDAK tampil di daftar & ringkasan ini; lembur punya Approval Lembur sendiri
 * (/overtime-requests). Rentang tanggal = pengajuan yang tanggalnya beririsan dengan rentang itu.
 *   POST /leave-requests/{id}/reject          { reason_code, reason, note_for_employee? }
 */
class SelfServiceRequestController extends Controller
{
    public const REJECT_REASONS = ['team_short', 'attachment_invalid', 'too_late', 'other'];

    private const EXPORT_HEADERS = [
        'Karyawan', 'NIK', 'No. Registrasi', 'Status Karyawan', 'Jabatan', 'Subunit', 'Objek Penempatan', 'Regu', 'Jenis', 'Rincian',
        'Tanggal Mulai', 'Tanggal Selesai', 'Durasi', 'Diajukan', 'Atasan', 'Keputusan Atasan', 'Lampiran', 'Status',
    ];

    private const STATUS_LABELS = [
        'pending_supervisor' => 'Menunggu Atasan', 'pending_hr' => 'Menunggu Verifikasi', 'approved' => 'Disetujui',
        'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan',
    ];

    public function __construct(
        private SelfServicePresenter $presenter,
        private SelfServiceService $service,
        private SelfServiceRequestQuery $query,
    ) {}

    /**
     * Daftar pengajuan
     *
     * Bawaan sort -submitted_at (terbaru dulu), semua status.
     */
    public function index(SelfServiceRequestListRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $base = $this->query->base($filters);
        $types = $filters['type'];
        $statuses = $filters['status'];
        $counts = [
            'by_type' => [
                'all' => $this->query->whereTypeAndStatus(clone $base, [], $statuses)->count(),
                ...collect(SelfServiceRequestQuery::WEB_TYPES)->mapWithKeys(fn (string $type) => [
                    $type => $this->query->whereTypeAndStatus(clone $base, [$type], $statuses)->count(),
                ])->all(),
            ],
            'by_status' => collect(SelfServiceStatus::cases())->mapWithKeys(fn (SelfServiceStatus $status) => [
                $status->value => $this->query->whereTypeAndStatus(clone $base, $types, [$status->value])->count(),
            ])->all(),
        ];

        return ApiResponse::success(
            Paginated::of($this->query->query($filters)->with(SelfServicePresenter::RELATIONS), $request->input('per_page'), $request->input('page'),
                fn (SelfServiceRequest $item) => $this->presenter->webItem($item), ['counts' => $counts]),
            'Daftar pengajuan.',
        );
    }

    /**
     * Ringkasan pengajuan
     *
     * flow = pengajuan yang tanggalnya beririsan dengan rentang (saringan sama dengan daftar, tanpa jenis/status).
     * avg_process_days = rata-rata hari dari diajukan sampai keputusan akhir, pengajuan yang selesai dalam rentang.
     */
    public function summary(SelfServiceRequestListRequest $request): JsonResponse
    {
        $filters = $request->filters();
        $month = Carbon::parse(($filters['period'] ?? LocalTime::today()->format('Y-m')).'-01');
        [$from, $to] = filled($filters['date_from'])
            ? [Carbon::parse($filters['date_from'])->startOfDay(), Carbon::parse($filters['date_to'])->endOfDay()]
            : [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()->endOfDay()];
        $overdueBefore = now()->subDays(SelfServiceSetting::current()->supervisor_reminder_days);
        $web = fn () => SelfServiceRequest::query()->where('type', '!=', SelfServiceType::Overtime->value);
        $decidedIn = fn (string $column) => $web()->whereBetween($column, [$from, $to]);
        $inRange = fn () => $this->query->base($filters);

        $rejectedBySupervisor = $decidedIn('supervisor_decided_at')->where('supervisor_decision', 'rejected')->count();
        $rejectedByHr = $decidedIn('hr_decided_at')->where('status', SelfServiceStatus::Rejected)->count();
        $flowRejectedBySupervisor = $inRange()->where('status', SelfServiceStatus::Rejected)->where('supervisor_decision', 'rejected')->count();
        $flowRejected = $inRange()->where('status', SelfServiceStatus::Rejected)->count();

        return ApiResponse::success([
            'period' => $month->format('Y-m'),
            'pending_hr' => $web()->where('status', SelfServiceStatus::PendingHr)->count(),
            'pending_supervisor' => $web()->where('status', SelfServiceStatus::PendingSupervisor)->count(),
            'pending_supervisor_overdue' => $web()->where('status', SelfServiceStatus::PendingSupervisor)->where('submitted_at', '<=', $overdueBefore)->count(),
            'approved_this_month' => $decidedIn('hr_decided_at')->where('status', SelfServiceStatus::Approved)->count(),
            'rejected_this_month' => ['total' => $rejectedBySupervisor + $rejectedByHr, 'by_supervisor' => $rejectedBySupervisor, 'by_hr' => $rejectedByHr],
            // Kartu Alur Approval: pengajuan yang tanggalnya beririsan dengan rentang (tanpa yang dibatalkan).
            'flow' => [
                'submitted' => $inRange()->where('status', '!=', SelfServiceStatus::Cancelled)->count(),
                'pending_supervisor' => $inRange()->where('status', SelfServiceStatus::PendingSupervisor)->count(),
                'pending_supervisor_overdue' => $inRange()->where('status', SelfServiceStatus::PendingSupervisor)->where('submitted_at', '<=', $overdueBefore)->count(),
                'pending_hr' => $inRange()->where('status', SelfServiceStatus::PendingHr)->count(),
                'approved' => $inRange()->where('status', SelfServiceStatus::Approved)->count(),
                'rejected' => $flowRejected,
                'rejected_by_supervisor' => $flowRejectedBySupervisor,
                'rejected_by_hr' => $flowRejected - $flowRejectedBySupervisor,
                'avg_process_days' => $this->averageProcessDays($web(), $from, $to),
            ],
        ], 'Ringkasan pengajuan.');
    }

    /**
     * Ekspor Approval Izin/Cuti (Excel)
     *
     * Saringan & sort sama dengan daftar, tanpa halaman. Nama file di header Content-Disposition.
     */
    public function export(SelfServiceRequestListRequest $request): BinaryFileResponse
    {
        $filters = $request->filters();
        $month = Carbon::parse(($filters['period'] ?? LocalTime::today()->format('Y-m')).'-01');
        [$from, $to] = filled($filters['date_from'])
            ? [Carbon::parse($filters['date_from']), Carbon::parse($filters['date_to'])]
            : [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()];

        $rows = [];
        foreach ($this->query->query($filters)->with(SelfServicePresenter::RELATIONS)->get()->chunk(200) as $chunk) {
            foreach ($chunk as $item) {
                $rows[] = $this->exportRow($item);
            }
        }

        return TableWorkbook::download(
            "Approval Izin Cuti {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}.xlsx",
            'Approval Izin Cuti',
            "Periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}",
            self::EXPORT_HEADERS,
            $rows,
        );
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

        return ApiResponse::success([
            'approved' => array_map(fn (string $id) => ['id' => $id], $verified),
            'verified' => $verified,
            'failed' => $failed,
        ], count($verified).' pengajuan diverifikasi.');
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

    /**
     * Tolak massal
     *
     * Alasan yang sama untuk semua. Hasil: { rejected: [id], failed: [{ id, message }] }.
     */
    public function rejectBulk(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string'],
            'reason_code' => ['required', Rule::in(self::REJECT_REASONS)],
            'reason' => ['required', 'string', 'max:1000'],
            'note_for_employee' => ['nullable', 'string', 'max:1000'],
        ], ['reason.required' => 'Alasan penolakan wajib diisi']);
        $rejected = [];
        $failed = [];
        foreach (array_values(array_unique($input['ids'])) as $id) {
            $item = SelfServiceRequest::query()->where('type', '!=', SelfServiceType::Overtime->value)->find($id);
            if ($item === null) {
                $failed[] = ['id' => $id, 'message' => 'Pengajuan tidak ditemukan'];

                continue;
            }
            try {
                $this->service->reject($item, $input['reason_code'], $input['reason'], $input['note_for_employee'] ?? null);
                $rejected[] = $id;
            } catch (ValidationException $exception) {
                $failed[] = ['id' => $id, 'message' => (string) collect($exception->errors())->flatten()->first()];
            }
        }

        return ApiResponse::success(['rejected' => $rejected, 'failed' => $failed], count($rejected).' pengajuan ditolak.');
    }

    /** @return list<string|int|float|null> */
    private function exportRow(SelfServiceRequest $item): array
    {
        $row = $this->presenter->webItem($item);
        $employee = $row['employee'];
        $supervisor = $row['supervisor'];
        $duration = $row['duration'];

        return [
            $employee['name'], $employee['nik'], $employee['registration_number'], $employee['employment_status'],
            $employee['position_title'], $employee['sub_unit']['name'] ?? null, $employee['placement_object_name'], $employee['work_group_name'],
            $item->type->label(), $row['summary'],
            $item->start_date->format('d-m-Y'), $item->end_date->format('d-m-Y'),
            $duration['hours'] !== null ? SelfServiceRequest::number((float) $duration['hours']).' jam' : SelfServiceRequest::number((float) $duration['days']).' hari',
            $item->submitted_at?->format('d-m-Y H:i'),
            $supervisor['name'] ?? null,
            match ($supervisor['decision'] ?? null) {
                'approved' => 'Disetujui',
                'rejected' => 'Ditolak',
                default => 'Menunggu',
            },
            $row['attachments_count'] > 0 ? ($row['attachments_count'] > 1 ? "{$row['attachments_count']} file" : $row['attachment_label']) : null,
            self::STATUS_LABELS[$item->status->value] ?? $item->status->value,
        ];
    }

    /** Rata-rata hari (1 desimal) dari diajukan sampai keputusan akhir; pengajuan yang selesai dalam rentang. */
    private function averageProcessDays(Builder $web, Carbon $from, Carbon $to): ?float
    {
        $finished = $web
            ->whereIn('status', [SelfServiceStatus::Approved->value, SelfServiceStatus::Rejected->value])
            ->where(fn (Builder $decided) => $decided->whereBetween('hr_decided_at', [$from, $to])
                ->orWhere(fn (Builder $supervisor) => $supervisor->whereNull('hr_decided_at')->whereBetween('supervisor_decided_at', [$from, $to])))
            ->get(['submitted_at', 'hr_decided_at', 'supervisor_decided_at']);
        if ($finished->isEmpty()) {
            return null;
        }
        $days = $finished->map(fn (SelfServiceRequest $item) => max(0, $item->submitted_at->diffInSeconds($item->hr_decided_at ?? $item->supervisor_decided_at)) / 86400);

        return round($days->avg(), 1);
    }
}
