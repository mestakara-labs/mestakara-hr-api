<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\PositionAssignment;
use App\Models\Schedule;
use App\Models\WorkGroupMember;
use App\Services\Mobile\EmployeeContext;
use App\Support\LocalTime;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Data organisasi & notifikasi di aplikasi (mock_organization.dart, mock_auth.dart).
 *
 *   GET  /mobile/work-group            kelompok kerja: lokasi, pola minggu ini, atasan, anggota
 *   GET  /mobile/assignment-history    riwayat jabatan
 *   GET  /mobile/notifications         50 notifikasi terbaru
 *   POST /mobile/notifications/read    { ids?: [] } tandai dibaca (kosong = semua)
 */
class MobileOrganizationController extends Controller
{
    public function __construct(private EmployeeContext $context) {}

    /**
     * Kelompok kerja
     */
    public function workGroup(Request $request): JsonResponse
    {
        $employee = $request->user()->employee;
        $group = $this->context->workGroups($employee)->load(['subUnit', 'workPattern', 'locations', 'members.employee'])->first();
        if ($group === null) {
            return MobileResponse::ok(null);
        }

        $today = LocalTime::today();
        $todayDate = $today->toDateString();
        $members = $group->members->filter(fn (WorkGroupMember $member) => $member->isActiveOn($todayDate))->pluck('employee')->filter()->unique('id')->sortBy('name');
        $codes = AttendanceDay::query()->whereIn('employee_id', $members->pluck('id'))->whereDate('date', $todayDate)->pluck('status_code', 'employee_id');
        $shifts = Schedule::query()->with('shift')->whereIn('employee_id', $members->pluck('id'))->whereDate('work_date', $todayDate)->get()->keyBy('employee_id');
        $weekStart = $today->copy()->startOfWeek();
        $mySchedules = Schedule::query()->with('shift')->where('employee_id', $employee->id)
            ->whereDateBetween('work_date', $weekStart->toDateString(), $weekStart->copy()->addDays(6)->toDateString())
            ->get()->keyBy(fn (Schedule $schedule) => $schedule->work_date->toDateString());
        $supervisor = $this->context->directSupervisors($employee)->first();
        $supervisorMain = $supervisor === null ? null : $this->context->mainAssignment($supervisor);

        return MobileResponse::ok([
            'id' => $group->id,
            'name' => $group->name,
            'sub_unit_name' => $group->subUnit?->name,
            'work_pattern' => $group->workPattern?->name,
            'employment_status' => $employee->employment_status,
            'locations' => $group->locations->where('is_active', true)->sortBy('name')->map(fn ($location) => ['name' => $location->name, 'radius_m' => $location->radius_m])->values(),
            'week_pattern' => collect(range(0, 6))->map(function (int $offset) use ($weekStart, $mySchedules) {
                $schedule = $mySchedules->get($weekStart->copy()->addDays($offset)->toDateString());

                return $schedule === null ? '-' : ($schedule->shift?->code ?? 'L');
            })->all(),
            'supervisor' => $supervisor === null ? null : [
                'name' => $supervisor->name,
                'position_name' => $supervisorMain?->position?->title,
                'phone' => $supervisor->phone,
            ],
            'members' => $members->map(fn (Employee $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'position_name' => $this->context->mainAssignment($member)?->position?->title,
                'today_code' => $codes[$member->id] ?? ($shifts->get($member->id)?->shift?->code ?? ($shifts->has($member->id) ? 'L' : '-')),
                'is_me' => $member->id === $employee->id,
            ])->values(),
        ]);
    }

    /**
     * Riwayat jabatan
     */
    public function assignmentHistory(Request $request): JsonResponse
    {
        $employee = $request->user()->employee->load(['assignments.position', 'assignments.subUnit']);
        $today = LocalTime::today();

        return MobileResponse::ok([
            'service_length' => $employee->hire_date === null ? null : self::duration($employee->hire_date, $today),
            'employment_status' => $employee->employment_status,
            'items' => $employee->assignments->sortByDesc('start_date')->map(fn (PositionAssignment $assignment) => [
                'position_name' => $assignment->position?->title,
                'unit_name' => $assignment->subUnit?->name,
                'start_date' => $assignment->start_date->toDateString(),
                'end_date' => $assignment->end_date?->toDateString(),
                'duration' => self::duration($assignment->start_date, $assignment->end_date ?? $today),
                'assignment_status' => $assignment->assignment_status instanceof \BackedEnum ? $assignment->assignment_status->value : $assignment->assignment_status,
                'decree_number' => $assignment->decree_number,
                'decree_date' => $assignment->decree_date?->toDateString(),
            ])->values(),
        ]);
    }

    /**
     * Notifikasi
     */
    public function notifications(Request $request): JsonResponse
    {
        $items = MobileNotification::query()->where('user_id', $request->user()->id)->latest('created_at')->limit(50)->get();

        return MobileResponse::ok($items->map(fn (MobileNotification $notification) => [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'body' => $notification->body,
            'data' => $notification->data,
            'created_at' => LocalTime::isoInstant($notification->created_at),
            'is_read' => $notification->read_at !== null,
        ])->values());
    }

    /**
     * Tandai notifikasi dibaca
     */
    public function readNotifications(Request $request): JsonResponse
    {
        $request->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['string']]);
        $updated = MobileNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->when($request->filled('ids'), fn ($query) => $query->whereKey($request->input('ids')))
            ->update(['read_at' => now()]);

        return MobileResponse::ok(['updated' => $updated]);
    }

    /** "2 th 10 bln" */
    private static function duration(Carbon $from, Carbon $to): string
    {
        $diff = $from->diff($to);
        $parts = array_filter([$diff->y > 0 ? "{$diff->y} th" : null, $diff->m > 0 ? "{$diff->m} bln" : null]);

        return $parts === [] ? "{$diff->d} hr" : implode(' ', $parts);
    }
}
