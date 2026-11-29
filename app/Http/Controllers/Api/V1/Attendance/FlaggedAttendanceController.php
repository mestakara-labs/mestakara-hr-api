<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Enums\AttendanceFlag;
use App\Enums\AttendanceReviewStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\WorkGroup;
use App\Models\WorkGroupMember;
use App\Services\Mobile\ShiftWindow;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ABSEN BERTANDA (Bagian C): absen mobile di luar area, offline, oleh atasan, dinas luar, atau ditolak karena periode
 * dikunci. Absen tanpa tanda tidak masuk daftar. Isi curhat tidak pernah ikut.
 *
 *   GET  /flagged-attendances?period=&flags[]=&review_status=&sub_unit_id=&work_group_id=&search=&sort=date&page=
 *   GET  /flagged-attendances/summary?period=
 *   POST /flagged-attendances/review              { ids: [], note? }  → Diterima (reviewed)
 *   POST /flagged-attendances/direct-correction   { ids: [], note? }  → Arahkan Koreksi (needs_correction)
 *
 * Admin Sub Unit: absen karyawan yang bertugas di sub unitnya pada TANGGAL absen. Tinjauan tidak masuk log audit umum
 * (cukup reviewed_by / reviewed_at).
 */
class FlaggedAttendanceController extends Controller
{
    /**
     * Daftar absen bertanda
     */
    public function index(Request $request, SubUnitAccess $access): JsonResponse
    {
        $filters = $this->validateFilters($request, $access);
        $query = $this->query($filters, $access)
            ->with(['event.employee', 'event.location', 'event.recorder.employee', 'event.schedule.shift', 'reviewer']);

        $sort = $request->input('sort') === 'date' ? 'asc' : 'desc';
        $query->orderBy(AttendanceEvent::query()->select('occurred_at')->whereColumn('attendance_events.id', 'attendance_event_reviews.attendance_event_id'), $sort);

        $page = Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (AttendanceEventReview $review) => $review);
        $groups = $this->workGroupsOf(collect($page['items'])->map(fn (AttendanceEventReview $review) => $review->event));
        $page['items'] = array_map(fn (AttendanceEventReview $review) => $this->item($review, $groups), $page['items']);

        return ApiResponse::success($page, 'Daftar absen bertanda.');
    }

    /**
     * Ringkasan absen bertanda
     */
    public function summary(Request $request, SubUnitAccess $access): JsonResponse
    {
        $filters = $this->validateFilters($request, $access);
        $reviews = $this->query($filters, $access)->with('event')->get();

        $offline = $reviews->filter(fn (AttendanceEventReview $review) => in_array(AttendanceFlag::Offline->value, $review->flags, true));
        $delays = $offline->map(fn (AttendanceEventReview $review) => $this->syncDelay($review->event))->filter(fn ($delay) => $delay !== null);

        return ApiResponse::success([
            'period' => $filters['period'],
            'total' => $reviews->count(),
            'by_flag' => collect(AttendanceFlag::cases())->mapWithKeys(fn (AttendanceFlag $flag) => [
                $flag->value => $reviews->filter(fn (AttendanceEventReview $review) => in_array($flag->value, $review->flags, true))->count(),
            ]),
            'unreviewed' => $reviews->whereIn('status', [AttendanceReviewStatus::Pending, AttendanceReviewStatus::AwaitingSupervisor])->count(),
            'by_status' => collect(AttendanceReviewStatus::cases())->mapWithKeys(fn (AttendanceReviewStatus $status) => [
                $status->value => $reviews->where('status', $status)->count(),
            ]),
            'average_offline_sync_delay_minutes' => $delays->isEmpty() ? null : (int) round($delays->avg()),
            'supervisor_recorders' => $reviews->map(fn (AttendanceEventReview $review) => $review->event->recorded_by)->filter()->unique()->count(),
        ], 'Ringkasan absen bertanda.');
    }

    /**
     * Terima absen bertanda
     *
     * Hanya yang berstatus pending; 422 untuk yang diarahkan ke koreksi atau dinas luar yang menunggu persetujuan.
     */
    public function review(Request $request, SubUnitAccess $access): JsonResponse
    {
        return $this->decide($request, $access, AttendanceReviewStatus::Reviewed, 'Absen bertanda diterima.');
    }

    /**
     * Arahkan ke koreksi manual
     */
    public function directCorrection(Request $request, SubUnitAccess $access): JsonResponse
    {
        return $this->decide($request, $access, AttendanceReviewStatus::NeedsCorrection, 'Absen diarahkan ke koreksi manual.');
    }

    private function decide(Request $request, SubUnitAccess $access, AttendanceReviewStatus $target, string $message): JsonResponse
    {
        $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['string'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $ids = array_values(array_unique($request->input('ids')));
        $reviews = AttendanceEventReview::query()->with('event')->whereKey($ids)->get();
        if ($reviews->count() !== count($ids)) {
            throw ValidationException::withMessages(['ids' => 'Sebagian absen tidak ditemukan atau tidak bertanda']);
        }

        foreach ($reviews as $review) {
            $access->ensureEmployeeOn($review->event->employee_id, $review->event->work_date);
            if ($review->status === AttendanceReviewStatus::NeedsCorrection) {
                throw ValidationException::withMessages(['ids' => 'Absen yang sudah diarahkan ke koreksi tidak dapat diterima']);
            }
            if ($review->status === AttendanceReviewStatus::AwaitingSupervisor) {
                throw ValidationException::withMessages(['ids' => 'Absen dinas luar diputuskan lewat Verifikasi Pengajuan']);
            }
        }

        DB::transaction(function () use ($reviews, $request, $target) {
            foreach ($reviews as $review) {
                $review->update([
                    'status' => $target,
                    'note' => $request->input('note') ?? $review->note,
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                ]);
            }
        });

        return ApiResponse::success(['updated' => $reviews->count()], $message);
    }

    /**
     * @return array{period: string, flags: list<string>, review_status: ?string, sub_unit_id: ?string, work_group_id: ?string, search: string}
     */
    private function validateFilters(Request $request, SubUnitAccess $access): array
    {
        $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
            'flags' => ['nullable', 'array'],
            'flags.*' => [Rule::in(AttendanceFlag::values())],
            'review_status' => ['nullable', Rule::in(AttendanceReviewStatus::values())],
            'sub_unit_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'in:date,-date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);

        return [
            'period' => $request->input('period') ?? LocalTime::today()->format('Y-m'),
            'flags' => array_values((array) $request->input('flags', [])),
            'review_status' => $request->input('review_status'),
            'sub_unit_id' => $request->input('sub_unit_id'),
            'work_group_id' => $request->input('work_group_id'),
            'search' => trim((string) $request->input('search')),
        ];
    }

    /** @return Builder<AttendanceEventReview> */
    private function query(array $filters, SubUnitAccess $access): Builder
    {
        $from = Carbon::parse($filters['period'].'-01');
        $to = $from->copy()->endOfMonth();
        // Admin Sub Unit: hanya karyawan dikelola; filter sub unit hanya menyaring di dalamnya.
        $subUnitId = $filters['sub_unit_id'];

        return AttendanceEventReview::query()
            ->when($filters['review_status'], fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['flags'] !== [], fn (Builder $query) => $query->where(function (Builder $inner) use ($filters) {
                foreach ($filters['flags'] as $flag) {
                    $inner->orWhere('flags', 'like', '%"'.$flag.'"%');
                }
            }))
            ->whereHas('event', function (Builder $event) use ($from, $to, $filters, $subUnitId, $access) {
                $event->whereDateBetween('work_date', $from->toDateString(), $to->toDateString());
                $access->scopeEmployeeColumn($event, 'attendance_events.employee_id');
                if ($subUnitId !== null) {
                    // Sub unit pada TANGGAL absen (data histori).
                    $event->whereExists(fn (QueryBuilder $assignment) => $assignment->select(DB::raw(1))
                        ->from('position_assignments')
                        ->whereColumn('position_assignments.employee_id', 'attendance_events.employee_id')
                        ->where('position_assignments.sub_unit_id', $subUnitId)
                        ->whereColumn('position_assignments.start_date', '<=', 'attendance_events.work_date')
                        ->where(fn (QueryBuilder $end) => $end->whereNull('position_assignments.end_date')
                            ->orWhereColumn('position_assignments.end_date', '>=', 'attendance_events.work_date')));
                }
                if ($filters['work_group_id'] !== null) {
                    $event->whereExists(fn (QueryBuilder $member) => $member->select(DB::raw(1))
                        ->from('work_group_members')
                        ->whereColumn('work_group_members.employee_id', 'attendance_events.employee_id')
                        ->where('work_group_members.work_group_id', $filters['work_group_id'])
                        ->whereColumn('work_group_members.start_date', '<=', 'attendance_events.work_date')
                        ->where(fn (QueryBuilder $end) => $end->whereNull('work_group_members.end_date')
                            ->orWhereColumn('work_group_members.end_date', '>=', 'attendance_events.work_date')));
                }
                if ($filters['search'] !== '') {
                    $like = '%'.mb_strtolower($filters['search']).'%';
                    $event->whereHas('employee', fn (Builder $employee) => $employee
                        ->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(nik) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(registration_number) LIKE ?', [$like]));
                }
            });
    }

    /**
     * Regu tiap absen pada tanggalnya: [id absen => {id, name}].
     *
     * @param  Collection<int, AttendanceEvent>  $events
     * @return array<string, array{id: string, name: string}>
     */
    private function workGroupsOf($events): array
    {
        $members = WorkGroupMember::query()
            ->with('workGroup:id,name')
            ->whereIn('employee_id', $events->pluck('employee_id')->unique())
            ->get()
            ->groupBy('employee_id');

        $result = [];
        foreach ($events as $event) {
            $day = $event->work_date->toDateString();
            $member = $members->get($event->employee_id)?->first(fn (WorkGroupMember $member) => $member->isActiveOn($day));
            if ($member?->workGroup instanceof WorkGroup) {
                $result[$event->id] = ['id' => $member->workGroup->id, 'name' => $member->workGroup->name];
            }
        }

        return $result;
    }

    /** @param  array<string, array{id: string, name: string}>  $groups */
    private function item(AttendanceEventReview $review, array $groups): array
    {
        $event = $review->event;
        $schedule = $event->schedule;
        $areaChecked = $event->recorded_by === null && ! $event->isFieldDuty();

        return [
            'id' => $event->id,
            'employee' => ['id' => $event->employee->id, 'name' => $event->employee->name, 'nik' => $event->employee->nik, 'registration_number' => $event->employee->registration_number],
            'work_group' => $groups[$event->id] ?? null,
            'date' => $event->work_date->toDateString(),
            'event_type' => $event->event_type->value,
            'shift' => $schedule?->shift === null ? null : [
                'name' => $schedule->shift->name,
                'start' => $schedule->planned_start->format('H:i'),
                'end' => $schedule->planned_end->format('H:i'),
            ],
            'occurred_at' => LocalTime::iso($event->occurred_at),
            'time_source' => $event->time_source,
            'received_at' => LocalTime::isoInstant($event->received_at),
            'sync_delay_minutes' => $this->syncDelay($event),
            'status' => $event->status,
            'reject_code' => $event->reject_code,
            'attendance_label' => $schedule?->shift === null ? null : ShiftWindow::label($schedule, $event->event_type, $event->occurred_at),
            'location' => [
                'name' => $areaChecked ? $event->location?->name : null,
                'latitude' => $areaChecked ? $event->location?->latitude : null,
                'longitude' => $areaChecked ? $event->location?->longitude : null,
                'radius_m' => $areaChecked ? $event->location?->radius_m : null,
                'distance_m' => $areaChecked ? $event->distance_m : null,
                'accuracy_m' => $event->accuracy_m,
                'effective_distance_m' => $areaChecked ? $event->effective_distance_m : null,
                'event_latitude' => $event->latitude,
                'event_longitude' => $event->longitude,
            ],
            'flags' => $review->flags,
            'recorded_by' => $event->recorder === null ? null : ['id' => $event->recorder->id, 'name' => $event->recorder->employee?->name ?? $event->recorder->name],
            'device_name' => $event->device_name,
            'integrity' => [
                'rooted' => (bool) ($event->integrity['rooted'] ?? false),
                'emulator' => (bool) ($event->integrity['emulator'] ?? false),
                'mocked_location' => (bool) ($event->integrity['mocked_location'] ?? false),
                'developer_mode' => (bool) ($event->integrity['developer_mode'] ?? false),
            ],
            'mood' => $event->mood,
            'field_duty' => $event->field_duty,
            'review' => [
                'status' => $review->status->value,
                'note' => $review->note,
                'reviewed_by' => $review->reviewer === null ? null : ['id' => $review->reviewer->id, 'name' => $review->reviewer->name],
                'reviewed_at' => $review->reviewed_at?->toIso8601String(),
            ],
        ];
    }

    /** Jeda antara waktu kejadian dan waktu diterima server (menit), untuk absen offline. */
    private function syncDelay(AttendanceEvent $event): ?int
    {
        if (! $event->is_offline || $event->received_at === null) {
            return null;
        }

        return max(0, (int) $event->occurred_at->diffInMinutes(LocalTime::wallClockOf($event->received_at), false));
    }
}
