<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceEventType;
use App\Enums\AttendanceFlag;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\OvertimeEntry;
use App\Models\Schedule;
use App\Services\Employee\EmployeeIdentity;
use App\Services\Mobile\EmployeeContext;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * RIWAYAT ABSENSI SATU KARYAWAN (desain v2 Bagian F): kalender bulanan, daftar per tanggal, dan detail satu tanggal.
 * Dipakai layar Detail Absensi Karyawan dan tab Histori Absensi di detail Data Karyawan. Isi curhat tidak pernah ikut.
 *
 * Status hari kalender:
 *   present | late | outside_area   kode K (terlambat > outside_area > hadir)
 *   permit | sick | leave           kode I / S / C
 *   holiday                         hari libur nasional / perusahaan (tanpa absen)
 *   off                             libur jadwal (kode L / jadwal tanpa shift)
 *   absent                          kode M, atau jadwal kerja yang sudah lewat tanpa absen
 *   upcoming                        tanggal setelah hari ini
 */
class EmployeeAttendanceHistory
{
    public function __construct(private AttendanceRecords $records, private EmployeeContext $context) {}

    /** Karyawan ini punya data absensi harian (Casual / Daily Worker)? Karyawan Tetap tidak absen lewat aplikasi. */
    public static function hasAttendanceFeature(Employee $employee): bool
    {
        return $employee->hasDailyWage();
    }

    /** @return array<string, mixed> */
    public function calendar(Employee $employee, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay();
        $end = $start->copy()->endOfMonth();
        $today = LocalTime::today()->toDateString();
        $hasFeature = self::hasAttendanceFeature($employee);
        $employeePayload = [
            ...EmployeeIdentity::of($employee, min($end->toDateString(), $today)),
            'supervisor_name' => $this->context->supervisorName($employee),
        ];

        if (! $hasFeature) {
            return ['employee' => $employeePayload, 'has_attendance_feature' => false, 'month' => $month, 'days' => [], 'summary' => $this->emptySummary()];
        }

        $days = AttendanceDay::query()->where('employee_id', $employee->id)->whereDateBetween('date', $start->toDateString(), $end->toDateString())
            ->get()->keyBy(fn (AttendanceDay $day) => $day->date->toDateString());
        $schedules = Schedule::query()->with('shift')->where('employee_id', $employee->id)->whereDateBetween('work_date', $start->toDateString(), $end->toDateString())
            ->get()->keyBy(fn (Schedule $schedule) => $schedule->work_date->toDateString());
        $holidays = Holiday::query()->whereDateBetween('date', $start->toDateString(), $end->toDateString())->get()
            ->keyBy(fn (Holiday $holiday) => Carbon::parse($holiday->date)->toDateString());
        $outsideDates = $this->outsideAreaDates($employee->id, $start->toDateString(), $end->toDateString());

        $items = [];
        $summary = $this->emptySummary();
        for ($day = $start->copy(); $day->lessThanOrEqualTo($end); $day->addDay()) {
            $date = $day->toDateString();
            $record = $days->get($date);
            $schedule = $schedules->get($date);
            $status = $this->dayStatus($date, $today, $record, $schedule, $holidays->has($date), isset($outsideDates[$date]));
            $items[] = [
                'date' => $date,
                'status' => $status,
                'code' => $record?->status_code?->value ?? ($schedule === null ? null : ($schedule->shift?->code ?? AttendanceCode::DayOff->value)),
                'clock_in' => $record?->clock_in_at?->format('H:i'),
                'clock_out' => $record?->clock_out_at?->format('H:i'),
                'is_today' => $date === $today,
            ];
            match ($status) {
                'present' => $summary['present']++,
                'late' => [$summary['present']++, $summary['late']++],
                'outside_area' => [$summary['present']++, $summary['outside_area']++],
                'permit', 'sick', 'leave' => $summary['permit_sick_leave']++,
                'absent' => $summary['absent']++,
                'holiday' => $summary['holiday']++,
                default => null,
            };
        }

        return ['employee' => $employeePayload, 'has_attendance_feature' => true, 'month' => $month, 'days' => $items, 'summary' => $summary];
    }

    /**
     * Daftar per tanggal (baris Rekap Daftar Hadir tanpa employee) + ringkasan. overtime_minutes = jumlah menit lembur
     * tercatat (tabel lembur, termasuk pengajuan lembur yang sudah disetujui) dalam rentang.
     *
     * @return array{summary: array<string, int>, items: list<array<string, mixed>>}
     */
    public function records(Employee $employee, string $from, string $to): array
    {
        $rows = $this->records->query(['date_from' => $from, 'date_to' => $to, 'employee_id' => $employee->id, 'sort' => '-date'])->get();
        $items = array_map(function (array $item) {
            unset($item['employee']);

            return $item;
        }, $this->records->hydrate($rows));

        $summary = ['work_days' => 0, 'present' => 0, 'late' => 0, 'outside_area' => 0, 'permit_sick_leave' => 0, 'absent' => 0];
        foreach ($items as $item) {
            $code = $item['attendance_code'];
            if ($code === AttendanceCode::DayOff->value) {
                continue;
            }
            $summary['work_days']++;
            match (true) {
                in_array($code, [AttendanceCode::Work->value, AttendanceCode::DailyWorker->value], true) => $summary['present']++,
                in_array($code, [AttendanceCode::Permission->value, AttendanceCode::Sick->value, AttendanceCode::Leave->value], true) => $summary['permit_sick_leave']++,
                default => $summary['absent']++,
            };
            if (($item['clock_in']['note']['code'] ?? null) === 'late') {
                $summary['late']++;
            }
            if (in_array(AttendanceFlag::OutsideArea->value, $item['flags'], true)
                || ($item['clock_in']['inside_area'] ?? null) === false || ($item['clock_out']['inside_area'] ?? null) === false) {
                $summary['outside_area']++;
            }
        }

        $summary['overtime_minutes'] = (int) OvertimeEntry::query()->where('employee_id', $employee->id)
            ->whereDateBetween('date', $from, $to)->sum('duration_minutes');

        return ['summary' => $summary, 'items' => $items];
    }

    /**
     * Detail satu tanggal (pop up "Detail Absen"). Isi curhat TIDAK ikut; mood saja.
     *
     * @return array<string, mixed>|null null = tidak ada data hari itu
     */
    public function day(Employee $employee, string $date): ?array
    {
        $record = AttendanceDay::query()->with('schedule.shift')->where('employee_id', $employee->id)->whereDate('date', $date)->first();
        $schedule = $record?->schedule ?? Schedule::query()->with('shift')->where('employee_id', $employee->id)->whereDate('work_date', $date)->first();
        $events = AttendanceEvent::query()
            ->with(['location', 'review.reviewer'])
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $date)
            ->orderBy('occurred_at')
            ->get();
        if ($record === null && $events->isEmpty()) {
            return null;
        }

        $accepted = $events->where('status', AttendanceEvent::STATUS_ACCEPTED);
        $clockIn = $accepted->first(fn (AttendanceEvent $event) => $event->event_type === AttendanceEventType::ClockIn);
        $clockOut = $accepted->last(fn (AttendanceEvent $event) => $event->event_type === AttendanceEventType::ClockOut);
        $flagged = $events->filter(fn (AttendanceEvent $event) => $event->review !== null);
        $review = $flagged->first()?->review;

        return [
            'date' => $date,
            'shift' => $schedule?->shift === null ? null : [
                'code' => $schedule->shift->code,
                'name' => $schedule->shift->name,
                'start' => $schedule->planned_start?->format('H:i'),
                'end' => $schedule->planned_end?->format('H:i'),
            ],
            'clock_in' => $this->eventDetail($clockIn, $record?->clock_in_at),
            'clock_out' => $this->eventDetail($clockOut, $record?->clock_out_at),
            'work_minutes' => $record?->worked_minutes,
            'mood' => ['clock_in' => $clockIn?->mood, 'clock_out' => $clockOut?->mood],
            'review' => $review === null ? null : [
                'status' => $review->status->value,
                'note' => $review->note,
                'reviewed_by' => $review->reviewer === null ? null : ['id' => $review->reviewer->id, 'name' => $review->reviewer->name],
                'reviewed_at' => $review->reviewed_at?->toIso8601String(),
            ],
            'note' => $record?->notes,
            'source' => $record?->source?->value,
        ];
    }

    /** @return array<string, mixed>|null */
    private function eventDetail(?AttendanceEvent $event, ?Carbon $time): ?array
    {
        if ($event === null) {
            return $time === null ? null : [
                'device_time' => null, 'time' => $time->format('H:i'), 'received_at' => null, 'sync_delay_minutes' => null,
                'time_source' => null, 'location_name' => null, 'distance_m' => null, 'latitude' => null, 'longitude' => null,
                'accuracy_m' => null, 'radius_m' => null, 'device_name' => null, 'integrity' => null, 'flags' => [],
            ];
        }

        return [
            'device_time' => LocalTime::iso($event->device_time),
            'time' => $event->occurred_at->format('H:i'),
            'received_at' => LocalTime::isoInstant($event->received_at),
            'sync_delay_minutes' => $event->received_at === null ? null
                : max(0, (int) $event->occurred_at->diffInMinutes(LocalTime::wallClockOf($event->received_at), false)),
            'time_source' => $event->time_source,
            'location_name' => $event->isFieldDuty() ? ($event->field_duty['place'] ?? null) : $event->location?->name,
            'distance_m' => $event->distance_m,
            'latitude' => $event->latitude,
            'longitude' => $event->longitude,
            'accuracy_m' => $event->accuracy_m,
            'radius_m' => $event->location?->radius_m,
            'device_name' => $event->device_name,
            'integrity' => [
                'rooted' => (bool) ($event->integrity['rooted'] ?? false),
                'emulator' => (bool) ($event->integrity['emulator'] ?? false),
                'mocked_location' => (bool) ($event->integrity['mocked_location'] ?? false),
                'developer_mode' => (bool) ($event->integrity['developer_mode'] ?? false),
            ],
            'flags' => $event->review?->flags ?? [],
        ];
    }

    private function dayStatus(string $date, string $today, ?AttendanceDay $record, ?Schedule $schedule, bool $isHoliday, bool $outside): string
    {
        if ($record !== null) {
            return match ($record->status_code) {
                AttendanceCode::Work, AttendanceCode::DailyWorker => match (true) {
                    ($record->late_minutes ?? 0) > 0 => 'late',
                    $outside => 'outside_area',
                    default => 'present',
                },
                AttendanceCode::Permission => 'permit',
                AttendanceCode::Sick => 'sick',
                AttendanceCode::Leave => 'leave',
                AttendanceCode::DayOff => 'off',
                AttendanceCode::Absent => 'absent',
            };
        }

        return match (true) {
            $date > $today => 'upcoming',
            $isHoliday => 'holiday',
            $schedule === null || $schedule->shift_id === null => 'off',
            $date === $today => 'upcoming',
            default => 'absent',
        };
    }

    /** @return array<string, true> tanggal yang punya absen sendiri di luar area */
    private function outsideAreaDates(string $employeeId, string $from, string $to): array
    {
        return AttendanceEvent::query()
            ->where('employee_id', $employeeId)
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereNull('recorded_by')
            ->where('attendance_mode', 'regular')
            ->where('is_valid', false)
            ->whereDateBetween('work_date', $from, $to)
            ->get(['work_date'])
            ->mapWithKeys(fn (AttendanceEvent $event) => [$event->work_date->toDateString() => true])
            ->all();
    }

    /** @return array{present: int, late: int, outside_area: int, permit_sick_leave: int, absent: int, holiday: int} */
    private function emptySummary(): array
    {
        return ['present' => 0, 'late' => 0, 'outside_area' => 0, 'permit_sick_leave' => 0, 'absent' => 0, 'holiday' => 0];
    }
}
