<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\EmployeeActiveStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\PositionAssignment;
use App\Models\Schedule;
use App\Models\WorkGroupMember;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\SupervisorTree;
use App\Services\SelfService\OvertimeSubmission;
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
 *   GET  /mobile/organization          struktur organisasi: atasan berjenjang sampai puncak sub unit, saya, bawahan langsung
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
     * Struktur organisasi
     *
     * supervisors = atasan langsung lalu atasannya, naik sampai puncak sub unit saya (atasan di sub unit lain berhenti),
     * urut dari yang TERTINGGI. Bila punya beberapa atasan langsung, dipakai yang pertama menurut nama.
     * Per orang: { employee_id, name, initials, position_title, brm_level, employment_status, badge, is_direct_supervisor }.
     * badge = status kepegawaian singkat (Tetap / PKWT / Casual / Daily Worker); untuk saya = "BRM-n".
     */
    public function organization(Request $request, SupervisorTree $tree): JsonResponse
    {
        $employee = $request->user()->employee;
        $today = LocalTime::today();
        $main = $this->context->mainAssignment($employee, $today);
        $subUnitId = $main?->sub_unit_id;

        $chain = [];
        $seen = [$employee->id => true];
        $current = $employee;
        while (true) {
            $next = $this->context->directSupervisors($current, $today)->first(fn (Employee $supervisor) => ! isset($seen[$supervisor->id]));
            if ($next === null || ($subUnitId !== null && $this->context->mainAssignment($next, $today)?->sub_unit_id !== $subUnitId)) {
                break;
            }
            $seen[$next->id] = true;
            $chain[] = $next;
            $current = $next;
        }

        $subordinates = Employee::query()
            ->whereKey($tree->directSubordinateIdsOf($employee->id, $today))
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->orderBy('name')
            ->get();
        $groupName = $this->context->workGroupName($employee, $today);

        return MobileResponse::ok([
            'title' => implode(' · ', array_filter([$groupName, $main?->subUnit?->name])),
            'work_group_name' => $groupName,
            'sub_unit_name' => $main?->subUnit?->name,
            'supervisors' => array_map(fn (Employee $supervisor) => $this->person($supervisor, $today, $supervisor->id === ($chain[0]->id ?? null)), array_reverse($chain)),
            'me' => $this->person($employee, $today, false, true),
            'subordinates' => $subordinates->map(fn (Employee $subordinate) => $this->person($subordinate, $today, false))->values(),
            'direct_subordinate_count' => $subordinates->count(),
            'source_note' => 'Data dari Master Organisasi',
        ]);
    }

    /** @return array<string, mixed> */
    private function person(Employee $employee, Carbon $date, bool $isDirectSupervisor, bool $isMe = false): array
    {
        $position = $this->context->mainAssignment($employee, $date)?->position;
        $status = $employee->employment_status === null ? null : trim(str_replace('Karyawan', '', $employee->employment_status));

        return [
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'initials' => OvertimeSubmission::initials($employee->name),
            'position_title' => $position?->title,
            'brm_level' => $position?->brm_level,
            'employment_status' => $employee->employment_status,
            'badge' => $isMe && $position !== null ? "BRM-{$position->brm_level}" : $status,
            'is_direct_supervisor' => $isDirectSupervisor,
        ];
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
