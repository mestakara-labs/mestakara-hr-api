<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\OvertimeSetting;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Services\Attendance\DwPay;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\SupervisorTree;
use App\Services\SelfService\OvertimeBatchPresenter;
use App\Services\SelfService\OvertimeSubmission;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lembur di aplikasi (desain mobile 28 Nov 2026). Mengajukan khusus Mandor / BRM-5 ke atas (can_submit_overtime),
 * untuk diri sendiri dan bawahan; satu dokumen per karyawan, dikelompokkan per kiriman (batch_id).
 * Bentuk item: lihat OvertimeBatchPresenter.
 *
 *   GET  /mobile/overtimes?month=YYYY-MM                  Pengajuan Saya: { month, summary, rules_note, items }
 *   GET  /mobile/overtimes/subordinate-proposals?month=   Usulan Bawahan (dari bawahan langsung): { month, summary, items }
 *   GET  /mobile/overtimes/candidates?date=&start_time=&end_time=   karyawan yang bisa dipilih + alur persetujuan
 *   GET  /mobile/overtimes/batches/{batchId}             detail satu kiriman
 *   POST /mobile/overtimes   { employee_ids[], date, start_time, end_time, description }  → 201 item
 *                            422 overtime_conflict { data.conflicts[] } — tidak ada yang dibuat
 */
class MobileOvertimeController extends Controller
{
    public function __construct(private OvertimeBatchPresenter $presenter, private OvertimeSubmission $submission) {}

    /**
     * Pengajuan Saya
     *
     * Kiriman yang saya ajukan + lembur saya yang diajukan orang lain + lembur saya yang dicatat admin tanpa pengajuan.
     * summary dihitung dari lembur SAYA sendiri (bukan anggota yang saya ajukan).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $employee = $request->user()->employee;
        [$month, $from, $to] = $this->month($request);
        $setting = OvertimeSetting::current();

        $requests = $this->overtimeQuery($from, $to)
            ->where(fn (Builder $query) => $query->where('submitted_by_employee_id', $employee->id)->orWhere('employee_id', $employee->id))
            // Kiriman orang lain yang memuat saya: hanya baris saya yang ikut.
            ->get();
        $linked = SelfServiceRequest::query()->where('employee_id', $employee->id)->whereNotNull('overtime_entry_id')->pluck('overtime_entry_id')->all();
        $entries = OvertimeEntry::query()->where('employee_id', $employee->id)->whereDateBetween('date', $from, $to)->get();
        $standalone = $entries->reject(fn (OvertimeEntry $entry) => in_array($entry->id, $linked, true));

        $items = collect([
            ...$this->presenter->batches($requests, $employee),
            ...$standalone->map(fn (OvertimeEntry $entry) => $this->presenter->entry($entry, $employee)),
        ])->sortByDesc(fn (array $item) => $item['date'].' '.($item['submitted_at'] ?? ''))->values();

        $mine = $requests->where('employee_id', $employee->id);
        $pendingMine = $mine->filter(fn (SelfServiceRequest $row) => $row->status->isPending());
        $countedMinutes = $entries->sum('duration_minutes') + $pendingMine->sum(fn (SelfServiceRequest $row) => (int) round($row->duration_hours * 60));
        $scheme = $employee->load('wageSchemes')->wageSchemeOn($month->copy()->endOfMonth());
        $pay = DwPay::make();
        $settings = SelfServiceSetting::current();

        return MobileResponse::ok([
            'month' => $month->format('Y-m'),
            'summary' => [
                'total_hours' => round($countedMinutes / 60, 2),
                'count' => $entries->count() + $pendingMine->count(),
                'approved_hours' => round($entries->sum('duration_minutes') / 60, 2),
                'pending_hours' => round($pendingMine->sum('duration_hours'), 2),
                'week_hours' => round($entries->filter(fn (OvertimeEntry $entry) => $entry->date->isSameWeek(LocalTime::today()))->sum('duration_minutes') / 60, 2),
                'type_label' => 'Lembur reguler',
                'max_hours_per_day' => $setting->max_hours_per_day,
                'max_hours_per_week' => $setting->max_hours_per_week,
                // Upah lembur yang sudah disetujui (estimasi, belum tentu sama dengan slip).
                'estimated_pay' => $scheme === null ? null : $pay->payForEntries($scheme, $entries->map(fn (OvertimeEntry $entry) => [
                    'date' => $entry->date->toDateString(), 'duration_minutes' => $entry->duration_minutes,
                ])->all()),
                // Estimasi bila yang masih menunggu ikut disetujui sesuai jam diajukan.
                'estimated_pay_with_pending' => $scheme === null ? null : $pay->payForEntries($scheme, [
                    ...$entries->map(fn (OvertimeEntry $entry) => ['date' => $entry->date->toDateString(), 'duration_minutes' => $entry->duration_minutes])->all(),
                    ...$pendingMine->map(fn (SelfServiceRequest $row) => ['date' => $row->start_date->toDateString(), 'duration_minutes' => (int) round($row->duration_hours * 60)])->values()->all(),
                ]),
            ],
            'rules_note' => collect([
                "Kelipatan {$setting->time_step_minutes} menit",
                'keterangan wajib diisi',
                "maks. {$setting->max_hours_per_day} jam/hari",
                "dicatat paling lambat H+{$settings->overtime_record_max_days_after}",
                $settings->overtime_min_start_after_shift_minutes === null ? null : "mulai paling cepat {$settings->overtime_min_start_after_shift_minutes} menit setelah shift",
            ])->filter()->implode(' · '),
            'items' => $items,
        ]);
    }

    /**
     * Usulan Bawahan
     *
     * Kiriman lembur yang diajukan bawahan LANGSUNG saya pada bulan itu (hanya dibaca; keputusan lewat /mobile/approvals).
     * summary: total_hours = jam × orang; hitungan status per kiriman.
     */
    public function subordinateProposals(Request $request, SupervisorTree $tree): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $employee = $request->user()->employee;
        [$month, $from, $to] = $this->month($request);
        $submitters = $tree->directSubordinateIdsOf($employee->id, LocalTime::today());

        $requests = $submitters === [] ? new Collection : $this->overtimeQuery($from, $to)->whereIn('submitted_by_employee_id', $submitters)->get();
        $items = collect($this->presenter->batches($requests, $employee));

        return MobileResponse::ok([
            'month' => $month->format('Y-m'),
            'summary' => [
                'total_hours' => round($items->sum(fn (array $item) => $item['hours'] * $item['employee_count']), 2),
                'proposal_count' => $items->count(),
                'people_count' => $items->sum('employee_count'),
                'submitter_count' => $items->pluck('submitted_by.employee_id')->unique()->count(),
                'pending' => $items->where('status', 'pending')->count(),
                'approved' => $items->where('status', 'approved')->count(),
                'rejected' => $items->where('status', 'rejected')->count(),
                'partial' => $items->where('status', 'partial')->count(),
            ],
            'items' => $items,
        ]);
    }

    /**
     * Karyawan yang bisa dipilih
     *
     * Saya + bawahan aktif pada tanggal itu. Bila jam diisi, tiap karyawan diberi `conflict` (null = bisa diajukan;
     * reason already_submitted | already_recorded | overlap_shift | too_early). approval_flow = atasan langsung saya → Superadmin.
     */
    public function candidates(Request $request, EmployeeContext $context, SupervisorTree $tree): JsonResponse
    {
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'date_format:H:i', 'required_with:end_time'],
            'end_time' => ['nullable', 'date_format:H:i', 'required_with:start_time'],
        ]);
        $employee = $request->user()->employee;
        $date = Carbon::parse($input['date']);
        $this->submission->ensureCanSubmit($employee, $date);
        $supervisors = Employee::query()->with('assignments.position', 'assignments.subUnit')->whereKey($tree->directSupervisorIdsOf($employee->id, $date))->orderBy('name')->get();

        return MobileResponse::ok([
            'date' => $date->toDateString(),
            'approval_flow' => [
                ...$supervisors->map(fn (Employee $supervisor) => [
                    'step' => 1, 'role' => 'supervisor', 'label' => 'Atasan', 'employee_id' => $supervisor->id, 'name' => $supervisor->name,
                    'position_title' => $context->mainAssignment($supervisor, $date)?->position?->title,
                ])->all(),
                ['step' => $supervisors->isEmpty() ? 1 : 2, 'role' => 'superadmin', 'label' => 'Persetujuan akhir', 'employee_id' => null, 'name' => 'Superadmin SDM', 'position_title' => null],
            ],
            'items' => $this->submission->candidates($employee, $date, $input['start_time'] ?? null, $input['end_time'] ?? null),
        ]);
    }

    /**
     * Detail kiriman
     *
     * Terlihat oleh pengaju, atasan pengaju (semua tingkat), dan karyawan di dalamnya / atasannya (hanya baris yang
     * menyangkut dirinya / bawahannya).
     */
    public function batch(Request $request, string $batchId, SupervisorTree $tree): JsonResponse
    {
        $employee = $request->user()->employee;
        $rows = SelfServiceRequest::query()
            ->with(OvertimeBatchPresenter::RELATIONS)
            ->where('type', SelfServiceType::Overtime)
            ->where('status', '!=', SelfServiceStatus::Cancelled->value)
            ->where(fn (Builder $query) => $query->where('batch_id', $batchId)->orWhere(fn (Builder $legacy) => $legacy->whereNull('batch_id')->whereKey($batchId)))
            ->get();
        if ($rows->isEmpty()) {
            throw new MobileException(404, 'Pengajuan lembur tidak ditemukan.', 'not_found');
        }

        $first = $rows->first();
        $date = $first->start_date;
        $seesAll = $first->submitterId() === $employee->id || $tree->isSupervisorOf($employee->id, $first->submitterId(), $date);
        if (! $seesAll) {
            $mine = array_flip([$employee->id, ...$tree->subordinateIdsOf($employee->id, $date)]);
            $rows = $rows->filter(fn (SelfServiceRequest $row) => isset($mine[$row->employee_id]))->values();
        }
        if ($rows->isEmpty()) {
            throw new MobileException(404, 'Pengajuan lembur tidak ditemukan.', 'not_found');
        }

        return MobileResponse::ok($this->presenter->batch($rows, $employee));
    }

    /**
     * Ajukan lembur
     *
     * employee_ids kosong = diri sendiri. Kode tolak: not_allowed (403 bukan Mandor/BRM-5; 422 karyawan di luar
     * bawahan), too_late, validation_failed, overtime_conflict (data.conflicts per karyawan).
     */
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employee_ids' => ['nullable', 'array', 'max:100'],
            'employee_ids.*' => ['string'],
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'description' => ['required', 'string', 'max:1000'],
        ], ['description.required' => 'Keterangan lembur wajib diisi.']);
        $employee = $request->user()->employee;
        if (empty($input['employee_ids'])) {
            $input['employee_ids'] = [$employee->id];
        }

        $created = $this->submission->submit($request->user(), $input);
        $created->load(OvertimeBatchPresenter::RELATIONS);

        return MobileResponse::ok($this->presenter->batch($created, $employee), status: 201);
    }

    /** @return array{0: Carbon, 1: string, 2: string} */
    private function month(Request $request): array
    {
        $month = Carbon::parse(($request->input('month') ?? LocalTime::today()->format('Y-m')).'-01');

        return [$month, $month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
    }

    /** Pengajuan lembur (kecuali dibatalkan) dengan tanggal di rentang itu. */
    private function overtimeQuery(string $from, string $to): Builder
    {
        return SelfServiceRequest::query()
            ->with(OvertimeBatchPresenter::RELATIONS)
            ->where('type', SelfServiceType::Overtime)
            ->where('status', '!=', SelfServiceStatus::Cancelled->value)
            ->whereDateBetween('start_date', $from, $to);
    }
}
