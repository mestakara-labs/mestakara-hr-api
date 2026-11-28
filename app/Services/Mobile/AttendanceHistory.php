<?php

namespace App\Services\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceEventType;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data absen karyawan untuk aplikasi (mock_attendance.dart, mock_schedule.dart):
 * beranda hari ini, riwayat per bulan, detail satu hari, dan jadwal.
 */
class AttendanceHistory
{
    public function __construct(private EmployeeContext $context) {}

    /** GET /mobile/today */
    public function today(Employee $employee): array
    {
        $today = LocalTime::today();
        $date = $today->toDateString();
        $schedule = $this->schedules($employee, $date, $date)->get($date);
        $events = $this->events($employee, $date, $date);
        $clockIn = $events->first(fn (AttendanceEvent $event) => $event->event_type === AttendanceEventType::ClockIn);
        $clockOut = $events->last(fn (AttendanceEvent $event) => $event->event_type === AttendanceEventType::ClockOut);
        $month = $today->copy()->startOfMonth()->toDateString();
        $days = AttendanceDay::query()->where('employee_id', $employee->id)->whereDateBetween('date', $month, $date);

        $recent = AttendanceEvent::query()
            ->with(['location', 'schedule.shift'])
            ->where('employee_id', $employee->id)
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->orderByDesc('occurred_at')
            ->limit(6)
            ->get()
            ->map(fn (AttendanceEvent $event) => [
                'event_type' => $event->event_type->value,
                'occurred_at' => LocalTime::iso($event->occurred_at),
                'location_name' => $this->locationName($event),
                'label' => $this->label($event),
            ])->values();

        return [
            'date' => $date,
            'server_time' => LocalTime::isoInstant(now()),
            'shift' => $schedule?->shift === null ? null : ShiftWindow::dayPayload($date, $schedule),
            'clock_in' => $clockIn === null ? null : $this->record($clockIn),
            'clock_out' => $clockOut === null ? null : $this->record($clockOut),
            'month_summary' => [
                'present_days' => (clone $days)->where('status_code', AttendanceCode::Work->value)->count(),
                'late_minutes' => (int) (clone $days)->sum('late_minutes'),
                'outside_area' => AttendanceEvent::query()
                    ->where('employee_id', $employee->id)
                    ->where('status', AttendanceEvent::STATUS_ACCEPTED)
                    ->whereNull('recorded_by')
                    ->where('is_valid', false)
                    ->whereDateBetween('work_date', $month, $date)
                    ->count(),
            ],
            'recent_events' => $recent,
        ];
    }

    /** GET /mobile/attendance-history?month=YYYY-MM */
    public function month(Employee $employee, string $month): array
    {
        $from = Carbon::parse($month.'-01');
        $to = $from->copy()->endOfMonth()->min(LocalTime::today());
        $days = $from->greaterThan($to) ? collect() : $this->days($employee, $from->toDateString(), $to->toDateString())
            ->map(fn (array $day) => collect($day)->except('events')->all())
            ->sortByDesc('date')
            ->values();

        $count = fn (string $code) => $days->where('code', $code)->count();
        $flag = fn (string $flag) => $days->filter(fn (array $day) => in_array($flag, $day['flags'], true))->count();
        $worked = $count(AttendanceCode::Work->value);
        $active = $days->where('code', '!=', AttendanceCode::DayOff->value)->count();

        return [
            'summary' => [
                'attendance_rate' => $active === 0 ? 0 : round($worked / $active * 100, 1),
                'worked_days' => $worked,
                'active_days' => $active,
                'counts' => collect(['K', 'I', 'S', 'C', 'M', 'L'])->mapWithKeys(fn (string $code) => [$code => $count($code)])->all(),
                'late_minutes' => (int) $days->sum('late_minutes'),
                'outside_area' => $flag('outside_area'),
                'offline' => $flag('offline'),
                'by_supervisor' => $flag('by_supervisor'),
            ],
            'days' => $days->all(),
        ];
    }

    /** GET /mobile/attendance-history/{date}: hari itu + setiap absen. null = belum ada data. */
    public function day(Employee $employee, string $date): ?array
    {
        $day = $this->days($employee, $date, $date)->first();
        if ($day === null) {
            return null;
        }

        $record = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $date)->first();

        return [
            ...$day,
            'work_minutes' => $record?->worked_minutes ?? 0,
            'early_leave_minutes' => $record?->early_leave_minutes ?? 0,
        ];
    }

    /**
     * GET /mobile/schedules?from=&to=: jadwal (cache offline), regu, dan hari libur mendatang.
     */
    public function schedules(Employee $employee, string $from, string $to): Collection
    {
        return Schedule::query()
            ->with('shift')
            ->where('employee_id', $employee->id)
            ->whereDateBetween('work_date', $from, $to)
            ->orderBy('work_date')
            ->get()
            ->keyBy(fn (Schedule $schedule) => $schedule->work_date->toDateString());
    }

    public function schedulePayload(Employee $employee, string $from, string $to): array
    {
        $schedules = $this->schedules($employee, $from, $to);
        $holidays = Holiday::query()->whereDateBetween('date', $from, $to)->get()->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());
        $items = [];
        for ($day = Carbon::parse($from); $day->lessThanOrEqualTo(Carbon::parse($to)); $day->addDay()) {
            $date = $day->toDateString();
            $items[] = ShiftWindow::dayPayload($date, $schedules->get($date), $holidays->get($date));
        }

        $groups = $this->context->workGroups($employee)->load('locations');

        return [
            'work_group' => $groups->isEmpty() ? null : [
                'name' => $groups->pluck('name')->implode(', '),
                'locations' => $groups->flatMap(fn ($group) => $group->locations->where('is_active', true)->pluck('name'))->unique()->values(),
            ],
            'items' => $items,
            'holidays' => Holiday::query()
                ->where('date', '>=', LocalTime::today()->toDateString())
                ->orderBy('date')
                ->limit(20)
                ->get()
                ->map(fn (Holiday $holiday) => ['date' => $holiday->date->toDateString(), 'name' => $holiday->name, 'type' => $holiday->type])
                ->values(),
        ];
    }

    /**
     * Hari-hari yang punya absensi, absen mobile, atau jadwal (libur) dalam rentang itu.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function days(Employee $employee, string $from, string $to): Collection
    {
        $records = AttendanceDay::query()
            ->with('updater')
            ->where('employee_id', $employee->id)
            ->whereDateBetween('date', $from, $to)
            ->get()
            ->keyBy(fn (AttendanceDay $day) => $day->date->toDateString());
        $events = $this->events($employee, $from, $to)->groupBy(fn (AttendanceEvent $event) => $event->work_date->toDateString());
        $schedules = $this->schedules($employee, $from, $to);
        $holidays = Holiday::query()->whereDateBetween('date', $from, $to)->get()->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());

        $dates = collect([...$records->keys(), ...$events->keys(), ...$schedules->keys()])->unique()->sort()->values();

        return $dates->map(function (string $date) use ($records, $events, $schedules, $holidays) {
            $record = $records->get($date);
            $dayEvents = $events->get($date, collect());
            $schedule = $schedules->get($date);
            $isOff = $schedule !== null && $schedule->shift === null;

            if ($record === null && $dayEvents->isEmpty() && ! $isOff) {
                return null;
            }

            $code = $record?->status_code?->value ?? ($isOff ? AttendanceCode::DayOff->value : ($dayEvents->isEmpty() ? null : AttendanceCode::Work->value));
            $flags = $dayEvents->flatMap(fn (AttendanceEvent $event) => $event->review?->flags ?? [])
                ->reject(fn (string $flag) => $flag === 'rejected_period_locked')->unique()->values()->all();
            $bySupervisor = $dayEvents->first(fn (AttendanceEvent $event) => $event->recorded_by !== null);

            return [
                'date' => $date,
                'shift_label' => $schedule?->shift === null
                    ? ($isOff ? 'Libur' : null)
                    : "Shift {$schedule->shift->name} · {$schedule->planned_start->format('H.i')}–{$schedule->planned_end->format('H.i')}",
                'code' => $code,
                'code_label' => $code === null ? null : (AttendanceCode::tryFrom($code)?->label() ?? $code),
                'clock_in' => LocalTime::iso($record?->clock_in_at),
                'clock_out' => LocalTime::iso($record?->clock_out_at),
                'flags' => $flags,
                'late_minutes' => $record?->late_minutes ?? 0,
                'recorded_by' => match (true) {
                    $record !== null && $record->source->value === 'manual' => 'Superadmin',
                    $bySupervisor !== null => 'Atasan · '.($bySupervisor->recorder?->employee?->name ?? $bySupervisor->recorder?->name),
                    $dayEvents->isNotEmpty() => 'Diri sendiri',
                    default => null,
                },
                'note' => $record?->notes ?? ($isOff ? $holidays->get($date)?->name : null)
                    ?? (in_array('outside_area', $flags, true) || in_array('offline', $flags, true) ? 'Absen bertanda ditinjau Superadmin.' : null),
                'events' => $dayEvents->map(fn (AttendanceEvent $event) => $this->eventPayload($event))->values()->all(),
            ];
        })->filter()->values();
    }

    /** @return Collection<int, AttendanceEvent> */
    private function events(Employee $employee, string $from, string $to): Collection
    {
        return AttendanceEvent::query()
            ->with(['location', 'review', 'recorder.employee', 'schedule.shift'])
            ->where('employee_id', $employee->id)
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereDateBetween('work_date', $from, $to)
            ->orderBy('occurred_at')
            ->get();
    }

    /** Satu absen di beranda (clock_in / clock_out hari ini). */
    private function record(AttendanceEvent $event): array
    {
        return [
            'id' => $event->id,
            'time' => LocalTime::iso($event->occurred_at),
            'label' => $this->label($event),
            'location_name' => $this->locationName($event),
            'is_valid' => $event->is_valid,
            'is_offline' => $event->is_offline,
            'mood' => $event->mood,
            'received_at' => LocalTime::isoInstant($event->received_at),
            'latitude' => $event->latitude,
            'longitude' => $event->longitude,
            'accuracy_m' => $event->accuracy_m,
            'distance_m' => $event->distance_m,
            'is_field_duty' => $event->isFieldDuty(),
            'by_supervisor' => $event->recorded_by !== null,
        ];
    }

    /** Satu absen di detail riwayat. */
    private function eventPayload(AttendanceEvent $event): array
    {
        return [
            'id' => $event->id,
            'event_type' => $event->event_type->value,
            'occurred_at' => LocalTime::iso($event->occurred_at),
            'received_at' => LocalTime::isoInstant($event->received_at),
            'is_offline' => $event->is_offline,
            'is_valid' => $event->is_valid,
            'location_name' => $this->locationName($event),
            'distance_m' => $event->distance_m,
            'accuracy_m' => $event->accuracy_m,
            'latitude' => $event->latitude,
            'longitude' => $event->longitude,
            'work_location' => $event->location === null ? null : [
                'id' => $event->location->id,
                'name' => $event->location->name,
                'latitude' => $event->location->latitude,
                'longitude' => $event->location->longitude,
                'radius_m' => $event->location->radius_m,
            ],
            'by_supervisor' => $event->recorded_by !== null,
            'is_field_duty' => $event->isFieldDuty(),
            'mood' => $event->mood,
        ];
    }

    private function locationName(AttendanceEvent $event): ?string
    {
        return match (true) {
            $event->isFieldDuty() => 'Dinas luar',
            $event->recorded_by !== null => 'Dicatat atasan',
            default => $event->location?->name,
        };
    }

    private function label(AttendanceEvent $event): ?string
    {
        $schedule = $event->schedule;

        return $schedule?->shift === null ? null : ShiftWindow::label($schedule, $event->event_type, $event->occurred_at);
    }
}
