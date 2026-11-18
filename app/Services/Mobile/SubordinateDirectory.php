<?php

namespace App\Services\Mobile;

use App\Enums\AttendanceEventType;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\User;
use App\Support\LocalTime;
use Illuminate\Support\Collection;

/**
 * Daftar bawahan yang boleh diabsenkan (PROXY-01/02, mock_proxy.dart): seluruh keturunan Casual aktif hari ini,
 * dengan status absen hari ini. Filter not_clocked_in | not_clocked_out | all, cari nama / NIK / No. Reg, 20 per halaman.
 */
class SubordinateDirectory
{
    public const PER_PAGE = 20;

    public function __construct(private MobileCapabilities $capabilities, private EmployeeContext $context) {}

    /** @return array{items: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function page(User $supervisor, string $filter, string $search, int $page): array
    {
        $today = LocalTime::today();
        $ids = $this->capabilities->casualSubordinateIds($supervisor->employee, $today);
        $employees = Employee::query()
            ->with(['assignments.position', 'assignments.subUnit'])
            ->whereKey($ids)
            ->orderBy('name')
            ->get();

        $records = AttendanceEvent::query()
            ->with('recorder.employee', 'employee')
            ->whereIn('employee_id', $ids)
            ->whereDate('work_date', $today->toDateString())
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->get()
            ->groupBy('employee_id');

        $all = $employees->map(fn (Employee $employee) => $this->row($employee, $records->get($employee->id, collect())));
        $notIn = fn (array $row) => $row['clock_in'] === null;
        $notOut = fn (array $row) => $row['clock_in'] !== null && $row['clock_out'] === null;

        $list = match ($filter) {
            'not_clocked_in' => $all->filter($notIn),
            'not_clocked_out' => $all->filter($notOut),
            default => $all,
        };
        $needle = mb_strtolower(trim($search));
        if ($needle !== '') {
            $list = $list->filter(fn (array $row) => str_contains(mb_strtolower($row['name']), $needle)
                || str_contains(mb_strtolower((string) $row['nik']), $needle)
                || str_contains(mb_strtolower((string) $row['registration_number']), $needle));
        }
        $list = $list->values();
        $lastPage = max((int) ceil($list->count() / self::PER_PAGE), 1);

        return [
            'items' => $list->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values()->all(),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => self::PER_PAGE,
                'total' => $list->count(),
                'counts' => [
                    'not_clocked_in' => $all->filter($notIn)->count(),
                    'not_clocked_out' => $all->filter($notOut)->count(),
                    'all' => $all->count(),
                ],
            ],
        ];
    }

    /**
     * Absen bawahan yang dicatat akun ini pada hari kerja itu (HIST-03).
     *
     * @return list<array<string, mixed>>
     */
    public function recordedBy(User $supervisor, string $date): array
    {
        return AttendanceEvent::query()
            ->with('employee')
            ->where('recorded_by', $supervisor->id)
            ->whereDate('work_date', $date)
            ->orderBy('occurred_at')
            ->get()
            ->map(fn (AttendanceEvent $event) => [
                'id' => $event->id,
                'employee_id' => $event->employee_id,
                'employee_name' => $event->employee?->name,
                'event_type' => $event->event_type->value,
                'time' => LocalTime::iso($event->occurred_at),
                'is_offline' => $event->is_offline,
                'status' => $event->status,
            ])
            ->values()
            ->all();
    }

    /** @param  Collection<int, AttendanceEvent>  $events */
    private function row(Employee $employee, Collection $events): array
    {
        $main = $this->context->mainAssignment($employee);
        $of = function (AttendanceEventType $type) use ($events) {
            $event = $events->first(fn (AttendanceEvent $event) => $event->event_type === $type);

            return $event === null ? null : [
                'time' => LocalTime::iso($event->occurred_at),
                'by_name' => $event->recorder === null
                    ? 'Diri sendiri'
                    : AttendanceIntake::shortName($event->recorder->employee?->name ?? $event->recorder->name),
            ];
        };

        return [
            'id' => $employee->id,
            'name' => $employee->name,
            'nik' => $employee->nik,
            'registration_number' => $employee->registration_number,
            'position_name' => $main?->position?->title,
            'group_name' => $this->context->workGroupName($employee),
            'clock_in' => $of(AttendanceEventType::ClockIn),
            'clock_out' => $of(AttendanceEventType::ClockOut),
        ];
    }
}
