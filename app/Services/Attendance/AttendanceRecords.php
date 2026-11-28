<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceEventType;
use App\Enums\AttendanceFlag;
use App\Enums\AttendanceMode;
use App\Enums\AttendanceSource;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\ManualAttendance;
use App\Models\Schedule;
use App\Services\Employee\EmployeeIdentity;
use App\Support\LocalTime;
use App\Support\SubUnitAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * REKAP DAFTAR HADIR (desain v2 Bagian E1): SATU BARIS PER KARYAWAN PER TANGGAL.
 *
 * Baris = gabungan (UNION) dari
 *   - attendance_days pada rentang (semua sumber: aplikasi, atasan, manual, unggah Excel), dan
 *   - jadwal kerja ber-shift sampai hari ini yang TIDAK punya attendance_days (= tidak hadir).
 * Identitas karyawan (sub unit, bidang, jabatan, objek, regu) diambil PADA TANGGAL baris. Admin Sub Unit: karyawan yang
 * bertugas di sub unitnya pada tanggal itu.
 *
 * Keterangan masuk/pulang dihitung dari attendance_days (terlambat & pulang cepat memakai toleransi shift):
 *   on_time | late | early_leave | no_clock_out | absent
 */
class AttendanceRecords
{
    public const NOTES = ['on_time', 'late', 'early_leave', 'no_clock_out', 'absent'];

    public const FLAGS = ['outside_area', 'offline', 'by_supervisor', 'field_duty', 'manual', 'rejected_period_locked'];

    public const RECORDERS = ['self', 'supervisor', 'admin'];

    /** clockInDistance / clockOutDistance = nama dari front end; clock_in_distance / clock_out_distance tetap diterima. */
    public const SORTS = ['employee', 'date', 'clockInDistance', 'clockOutDistance', 'clock_in_distance', 'clock_out_distance'];

    private const NOTE_LABELS = [
        'on_time' => 'Tepat Waktu', 'late' => 'Terlambat', 'early_leave' => 'Pulang Cepat',
        'no_clock_out' => 'Tidak Absen Pulang', 'absent' => 'Tidak Hadir',
    ];

    /** Urutan "terburuk" status tinjauan dalam satu hari. */
    private const REVIEW_SEVERITY = [
        'needs_correction' => 5, 'pending' => 4, 'awaiting_supervisor' => 3, 'corrected' => 2, 'reviewed' => 1,
    ];

    /** Cakupan akun yang sedang login (diambil saat dipakai: service ini boleh dipakai ulang lintas permintaan). */
    private function access(): SubUnitAccess
    {
        return app(SubUnitAccess::class);
    }

    /**
     * Query baris (employee_id, work_date, day_id) yang sudah disaring dan diurutkan.
     *
     * @param  array<string, mixed>  $filters  hasil AttendanceRecordRequest::filters()
     */
    public function query(array $filters): Builder
    {
        $from = $filters['date_from'];
        $to = $filters['date_to'];
        $today = LocalTime::today()->toDateString();

        // Tanggal dinormalkan dengan DATE() supaya sama di semua database ("YYYY-MM-DD", tanpa jam).
        $days = DB::table('attendance_days')
            ->selectRaw('employee_id, DATE(date) as work_date, id as day_id')
            ->whereDateBetween('date', $from, $to);
        $absent = DB::table('schedules')
            ->selectRaw('employee_id, DATE(work_date) as work_date, NULL as day_id')
            ->whereNotNull('shift_id')
            ->whereDateBetween('work_date', $from, min($to, $today))
            ->whereNotExists(fn (Builder $day) => $day->select(DB::raw(1))
                ->from('attendance_days')
                ->whereColumn('attendance_days.employee_id', 'schedules.employee_id')
                ->whereRaw('DATE(attendance_days.date) = DATE(schedules.work_date)'));

        $query = DB::query()
            ->fromSub($days->union($absent), 'r')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->leftJoin('attendance_days as d', 'd.id', '=', 'r.day_id')
            ->select('r.employee_id', 'r.work_date', 'r.day_id');

        if (filled($filters['employee_id'] ?? null)) {
            $query->where('r.employee_id', $filters['employee_id']);
        }

        $subUnitId = $filters['sub_unit_id'] ?? ($this->access()->isLimited() ? $this->access()->subUnitId : null);
        if ($subUnitId !== null) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment->where('pa.sub_unit_id', $subUnitId));
        }
        if ($this->access()->isLimited() && $subUnitId !== $this->access()->subUnitId) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment->where('pa.sub_unit_id', $this->access()->subUnitId));
        }
        if (filled($filters['division_id'] ?? null)) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment
                ->join('positions as p', 'p.id', '=', 'pa.position_id')
                ->where('p.division_id', $filters['division_id']));
        }
        if (($filters['position_title'] ?? []) !== []) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment
                ->join('positions as p', 'p.id', '=', 'pa.position_id')
                ->whereIn('p.title', $filters['position_title']));
        }
        if (($filters['sub_unit_ids'] ?? []) !== []) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment->whereIn('pa.sub_unit_id', $filters['sub_unit_ids']));
        }
        if (($filters['placement_object_name'] ?? []) !== []) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment
                ->join('placement_objects as po', 'po.id', '=', 'pa.placement_object_id')
                ->whereIn('po.name', $filters['placement_object_name']));
        }
        if (($filters['work_group_name'] ?? []) !== []) {
            $query->whereExists(fn (Builder $member) => $member->select(DB::raw(1))
                ->from('work_group_members as wgn')
                ->join('work_groups as wg', 'wg.id', '=', 'wgn.work_group_id')
                ->whereColumn('wgn.employee_id', 'r.employee_id')
                ->whereIn('wg.name', $filters['work_group_name'])
                ->whereRaw('DATE(wgn.start_date) <= r.work_date')
                ->where(fn (Builder $end) => $end->whereNull('wgn.end_date')->orWhereRaw('DATE(wgn.end_date) >= r.work_date')));
        }
        if (($filters['placement_object_id'] ?? []) !== []) {
            $this->whereAssignment($query, fn (Builder $assignment) => $assignment->whereIn('pa.placement_object_id', $filters['placement_object_id']));
        }
        if (filled($filters['work_group_id'] ?? null)) {
            $query->whereExists(fn (Builder $member) => $member->select(DB::raw(1))
                ->from('work_group_members as wgm')
                ->whereColumn('wgm.employee_id', 'r.employee_id')
                ->where('wgm.work_group_id', $filters['work_group_id'])
                ->whereRaw('DATE(wgm.start_date) <= r.work_date')
                ->where(fn (Builder $end) => $end->whereNull('wgm.end_date')->orWhereRaw('DATE(wgm.end_date) >= r.work_date')));
        }
        if (filled($filters['employment_status'] ?? null)) {
            $query->where('e.employment_status', $filters['employment_status']);
        }
        if (filled($filters['search'] ?? null)) {
            $like = '%'.mb_strtolower($filters['search']).'%';
            $query->where(fn (Builder $inner) => $inner
                ->whereRaw('LOWER(e.name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(e.nik) LIKE ?', [$like])
                ->orWhereRaw('LOWER(e.registration_number) LIKE ?', [$like]));
        }

        $this->whereColumnFilters($query, $filters);
        $this->orderBy($query, $filters['sort'] ?? '-date');

        return $query;
    }

    /**
     * Ubah baris query menjadi item daftar (23 kolom tabel).
     *
     * @param  iterable<object{employee_id: string, work_date: string, day_id: ?string}>  $keys
     * @return list<array<string, mixed>>
     */
    public function hydrate(iterable $keys): array
    {
        $keys = collect($keys)->map(fn ($row) => [
            'employee_id' => $row->employee_id,
            'date' => Carbon::parse($row->work_date)->toDateString(),
            'day_id' => $row->day_id,
        ]);
        if ($keys->isEmpty()) {
            return [];
        }

        $employeeIds = $keys->pluck('employee_id')->unique()->values()->all();
        $dates = $keys->pluck('date')->unique()->values()->all();
        $from = min($dates);
        $to = max($dates);

        $employees = Employee::query()->with(EmployeeIdentity::RELATIONS)->whereKey($employeeIds)->get()->keyBy('id');
        $days = AttendanceDay::query()->with('updater')->whereKey($keys->pluck('day_id')->filter()->all())->get()->keyBy('id');
        $events = AttendanceEvent::query()
            ->with(['review', 'location:id,name', 'recorder.employee:id,name'])
            ->whereIn('employee_id', $employeeIds)
            ->whereDateBetween('work_date', $from, $to)
            ->orderBy('occurred_at')
            ->get()
            ->groupBy(fn (AttendanceEvent $event) => $event->employee_id.'|'.$event->work_date->toDateString());
        $schedules = Schedule::query()
            ->with('shift')
            ->whereIn('employee_id', $employeeIds)
            ->whereDateBetween('work_date', $from, $to)
            ->get()
            ->keyBy(fn (Schedule $schedule) => $schedule->employee_id.'|'.$schedule->work_date->toDateString());
        $manuals = ManualAttendance::query()
            ->active()
            ->with(['creator.employee:id,name', 'location:id,name'])
            ->whereIn('employee_id', $employeeIds)
            ->whereDateBetween('date', $from, $to)
            ->latest()
            ->get()
            ->unique(fn (ManualAttendance $manual) => $manual->employee_id.'|'.$manual->date->toDateString())
            ->keyBy(fn (ManualAttendance $manual) => $manual->employee_id.'|'.$manual->date->toDateString());

        return $keys->map(function (array $key) use ($employees, $days, $events, $schedules, $manuals) {
            $index = $key['employee_id'].'|'.$key['date'];

            return $this->item(
                $employees->get($key['employee_id']),
                $key['date'],
                $key['day_id'] === null ? null : $days->get($key['day_id']),
                $events->get($index, collect()),
                $schedules->get($index),
                $manuals->get($index),
            );
        })->values()->all();
    }

    /**
     * Ringkasan untuk 4 kartu, kartu per sub unit, dan 3 kartu peringkat.
     *
     * @param  array<string, mixed>  $filters  hanya filter halaman (date_from, date_to, sub_unit_id, work_group_id)
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        $rows = $this->query($filters)
            ->addSelect(['d.status_code', 'd.late_minutes', 'd.early_leave_minutes', 'd.clock_in_at', 'd.clock_out_at', 'd.source'])
            ->get()
            ->map(fn ($row) => (object) [...(array) $row, 'work_date' => Carbon::parse($row->work_date)->toDateString()]);

        $employees = Employee::query()->with(EmployeeIdentity::RELATIONS)->whereKey($rows->pluck('employee_id')->unique()->all())->get()->keyBy('id');
        $reviews = $this->reviewsOf($rows, $filters['date_from'], $filters['date_to']);
        $fieldDutyKeys = AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->where('attendance_mode', AttendanceMode::FieldDuty->value)
            ->whereIn('employee_id', $rows->pluck('employee_id')->unique()->all())
            ->whereDateBetween('work_date', $filters['date_from'], $filters['date_to'])
            ->get(['employee_id', 'work_date'])
            ->map(fn (AttendanceEvent $event) => $event->employee_id.'|'.$event->work_date->toDateString())
            ->unique()
            ->flip();

        $subUnitOf = [];
        foreach ($rows as $row) {
            $main = $employees->get($row->employee_id)?->mainAssignment(Carbon::parse($row->work_date));
            $row->sub_unit_id = $main?->sub_unit_id;
            $row->sub_unit_name = $main?->subUnit?->name;
            $row->is_field_duty = isset($fieldDutyKeys[$row->employee_id.'|'.$row->work_date]);
            if ($row->sub_unit_id !== null) {
                $subUnitOf[$row->sub_unit_id] = $row->sub_unit_name;
            }
        }

        $total = $this->tally($rows);
        $unreviewed = $reviews->filter(fn (object $review) => in_array($review->status, ['pending', 'awaiting_supervisor'], true));
        $reviewsBySubUnit = $unreviewed->groupBy(fn (object $review) => $rows->first(fn ($row) => $row->employee_id === $review->employee_id && $row->work_date === $review->date)?->sub_unit_id);

        $bySubUnit = $rows->whereNotNull('sub_unit_id')->groupBy('sub_unit_id')->map(function (Collection $group, string $id) use ($subUnitOf, $reviewsBySubUnit) {
            $tally = $this->tally($group);

            return [
                'id' => $id,
                'name' => $subUnitOf[$id] ?? null,
                ...$this->unitLine($tally, $group->pluck('employee_id')->unique()->count(), $reviewsBySubUnit->get($id, collect())->count()),
            ];
        })->sortBy([['attendance_rate', 'asc'], ['name', 'asc']])->values()->all();

        return [
            'attendance' => [
                'rate' => $total['attendance_rate'],
                'present_days' => $total['present'],
                'scheduled_days' => $total['scheduled'],
                'from_app' => $total['from_app'],
                'manual' => $total['manual'],
                'field_duty' => $rows->where('is_field_duty', true)->count(),
                'avg_present_per_day' => $rows->where('is_present', true)->pluck('work_date')->unique()->count() === 0
                    ? 0 : (int) round($total['present'] / $rows->where('is_present', true)->pluck('work_date')->unique()->count()),
            ],
            'punctuality' => [
                'rate' => $total['punctuality_rate'],
                'on_time' => $total['on_time'],
                'late' => $total['late'],
                'avg_late_minutes' => $total['avg_late_minutes'],
                'early_leave' => $total['early_leave'],
                'no_clock_out' => $total['no_clock_out'],
            ],
            'absence' => [
                'days' => $total['absent'],
                'rate' => $total['scheduled'] === 0 ? 0.0 : round($total['absent'] / $total['scheduled'] * 100, 1),
                'permit' => $total['permit'],
                'sick' => $total['sick'],
                'leave' => $total['leave'],
                'without_notice' => $total['without_notice'],
            ],
            'needs_review' => [
                'unreviewed' => $unreviewed->count(),
                'flagged_total' => $reviews->count(),
                'outside_area' => $unreviewed->filter(fn (object $review) => $review->category === 'outside_area')->count(),
                'offline' => $unreviewed->filter(fn (object $review) => $review->category === 'offline')->count(),
                'rejected_period_locked' => $unreviewed->filter(fn (object $review) => $review->category === 'rejected_period_locked')->count(),
                'awaiting_supervisor' => $unreviewed->filter(fn (object $review) => $review->status === 'awaiting_supervisor')->count(),
            ],
            'by_sub_unit' => $bySubUnit,
            'unit_total' => $this->unitLine($total, $rows->pluck('employee_id')->unique()->count(), $unreviewed->count()),
            'ranking' => $this->ranking($rows, $employees),
        ];
    }

    // ---------------------------------------------------------------------
    // Saringan & urutan
    // ---------------------------------------------------------------------

    /** Ada penugasan yang berjalan pada tanggal baris dan memenuhi $extra. */
    private function whereAssignment(Builder $query, callable $extra): void
    {
        $query->whereExists(function (Builder $assignment) use ($extra) {
            $assignment->select(DB::raw(1))
                ->from('position_assignments as pa')
                ->whereColumn('pa.employee_id', 'r.employee_id')
                ->whereRaw('DATE(pa.start_date) <= r.work_date')
                ->where(fn (Builder $end) => $end->whereNull('pa.end_date')->orWhereRaw('DATE(pa.end_date) >= r.work_date'));
            $extra($assignment);
        });
    }

    /** Saringan judul kolom: mode, keterangan masuk/pulang, tanda, dicatat oleh, status tinjauan. */
    private function whereColumnFilters(Builder $query, array $filters): void
    {
        $eventsOfDay = fn (Builder $events) => $events->select(DB::raw(1))
            ->from('attendance_events as ev')
            ->whereColumn('ev.employee_id', 'r.employee_id')
            ->whereRaw('DATE(ev.work_date) = r.work_date');

        $modes = $filters['mode'] ?? [];
        if (count($modes) === 1) {
            $fieldDuty = fn (Builder $events) => $eventsOfDay($events)->where('ev.status', AttendanceEvent::STATUS_ACCEPTED)
                ->where('ev.attendance_mode', AttendanceMode::FieldDuty->value);
            $modes[0] === 'field_duty' ? $query->whereExists($fieldDuty) : $query->whereNotExists($fieldDuty);
        }

        foreach (['clock_in_note' => 'in', 'clock_out_note' => 'out'] as $key => $side) {
            $notes = $filters[$key] ?? [];
            if ($notes === []) {
                continue;
            }
            $query->where(function (Builder $any) use ($notes, $side) {
                foreach ($notes as $note) {
                    $any->orWhere(fn (Builder $one) => $this->noteCondition($one, $side, $note));
                }
            });
        }

        $flags = $filters['flags'] ?? [];
        if ($flags !== []) {
            $query->where(function (Builder $any) use ($flags, $eventsOfDay) {
                foreach ($flags as $flag) {
                    if ($flag === 'manual') {
                        $any->orWhere('d.source', AttendanceSource::Manual->value);

                        continue;
                    }
                    $any->orWhereExists(fn (Builder $events) => $eventsOfDay($events)
                        ->join('attendance_event_reviews as rv', 'rv.attendance_event_id', '=', 'ev.id')
                        ->where('rv.flags', 'like', '%"'.$flag.'"%'));
                }
            });
        }

        $recorders = $filters['recorded_by'] ?? [];
        if ($recorders !== []) {
            $sources = [];
            foreach ($recorders as $recorder) {
                $sources = [...$sources, ...match ($recorder) {
                    'self' => [AttendanceSource::Mobile->value, AttendanceSource::ImportExcel->value],
                    'supervisor' => [AttendanceSource::Supervisor->value],
                    'admin' => [AttendanceSource::Manual->value],
                }];
            }
            $query->whereIn('d.source', $sources);
        }

        $statuses = $filters['review_status'] ?? [];
        if ($statuses !== []) {
            $query->whereExists(fn (Builder $events) => $eventsOfDay($events)
                ->join('attendance_event_reviews as rv', 'rv.attendance_event_id', '=', 'ev.id')
                ->whereIn('rv.status', $statuses));
        }
    }

    private function noteCondition(Builder $query, string $side, string $note): void
    {
        $in = $side === 'in';
        match ($note) {
            'absent' => $query->whereNull('d.id')->orWhere('d.status_code', AttendanceCode::Absent->value),
            'late' => $in ? $query->where('d.late_minutes', '>', 0) : $query->whereRaw('1 = 0'),
            'early_leave' => $in ? $query->whereRaw('1 = 0') : $query->where('d.early_leave_minutes', '>', 0),
            'no_clock_out' => $in ? $query->whereRaw('1 = 0') : $query->whereNotNull('d.clock_in_at')->whereNull('d.clock_out_at'),
            'on_time' => $in
                ? $query->whereNotNull('d.clock_in_at')->where(fn (Builder $late) => $late->whereNull('d.late_minutes')->orWhere('d.late_minutes', 0))
                : $query->whereNotNull('d.clock_out_at')->where(fn (Builder $early) => $early->whereNull('d.early_leave_minutes')->orWhere('d.early_leave_minutes', 0)),
        };
    }

    private function orderBy(Builder $query, string $sort): void
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $field = match (ltrim($sort, '-')) {
            'clockInDistance' => 'clock_in_distance',
            'clockOutDistance' => 'clock_out_distance',
            default => ltrim($sort, '-'),
        };

        match ($field) {
            'employee' => $query->orderBy('e.name', $direction)->orderBy('r.work_date', 'desc'),
            'clock_in_distance', 'clock_out_distance' => $query->orderBy(
                DB::table('attendance_events as ev')
                    ->selectRaw('MIN(ev.distance_m)')
                    ->whereColumn('ev.employee_id', 'r.employee_id')
                    ->whereRaw('DATE(ev.work_date) = r.work_date')
                    ->where('ev.event_type', $field === 'clock_in_distance' ? AttendanceEventType::ClockIn->value : AttendanceEventType::ClockOut->value)
                    ->where('ev.status', AttendanceEvent::STATUS_ACCEPTED),
                $direction,
            )->orderBy('e.name'),
            default => $query->orderBy('r.work_date', $direction)->orderBy('e.name'),
        };
        $query->orderBy('r.employee_id');
    }

    // ---------------------------------------------------------------------
    // Satu baris
    // ---------------------------------------------------------------------

    /**
     * @param  Collection<int, AttendanceEvent>  $events
     * @return array<string, mixed>
     */
    private function item(Employee $employee, string $date, ?AttendanceDay $day, Collection $events, ?Schedule $schedule, ?ManualAttendance $manual): array
    {
        $accepted = $events->where('status', AttendanceEvent::STATUS_ACCEPTED);
        $isFieldDuty = $accepted->contains(fn (AttendanceEvent $event) => $event->isFieldDuty());
        $source = $day?->source;
        $flagged = $events->filter(fn (AttendanceEvent $event) => $event->review !== null);

        $flags = $flagged->flatMap(fn (AttendanceEvent $event) => $event->review->flags)->unique()->values()->all();
        if ($source === AttendanceSource::Manual) {
            $flags[] = 'manual';
        }
        $flags = array_values(array_intersect(self::FLAGS, $flags));

        $worst = $flagged->map(fn (AttendanceEvent $event) => $event->review->status->value)
            ->sortByDesc(fn (string $status) => self::REVIEW_SEVERITY[$status] ?? 0)
            ->first();
        $schedule ??= $day?->schedule;

        return [
            'id' => $day?->id ?? "{$employee->id}|{$date}",
            'employee' => EmployeeIdentity::of($employee, $date),
            'date' => $date,
            'mode' => $isFieldDuty ? AttendanceMode::FieldDuty->value : AttendanceMode::Regular->value,
            'attendance_code' => $day?->status_code?->value,
            'source' => $source?->value,
            'shift' => $schedule?->shift === null ? null : [
                'code' => $schedule->shift->code,
                'name' => $schedule->shift->name,
                'start' => $schedule->planned_start?->format('H:i') ?? substr((string) $schedule->shift->start_time, 0, 5),
                'end' => $schedule->planned_end?->format('H:i') ?? substr((string) $schedule->shift->end_time, 0, 5),
            ],
            'clock_in' => $this->clock($day, $accepted, AttendanceEventType::ClockIn, $manual),
            'clock_out' => $this->clock($day, $accepted, AttendanceEventType::ClockOut, $manual),
            'flags' => $flags,
            'recorded_by' => $this->recorder($employee, $day, $accepted, $manual),
            'manual_attendance_id' => $source === AttendanceSource::Manual ? $manual?->id : null,
            'review' => $worst === null ? null : [
                'status' => $worst,
                // Status per absen bertanda: FE mengirim id yang pending ke /flagged-attendances/review.
                'events' => $flagged->map(fn (AttendanceEvent $event) => ['id' => $event->id, 'status' => $event->review->status->value])->values()->all(),
                'flagged_event_ids' => $flagged->pluck('id')->values()->all(),
            ],
        ];
    }

    /**
     * Jam masuk / pulang hari itu. null bila tidak ada (kecuali hari tidak hadir: keterangan absent di jam masuk).
     *
     * @param  Collection<int, AttendanceEvent>  $accepted
     * @return array<string, mixed>|null
     */
    private function clock(?AttendanceDay $day, Collection $accepted, AttendanceEventType $type, ?ManualAttendance $manual): ?array
    {
        $isIn = $type === AttendanceEventType::ClockIn;
        $time = $isIn ? $day?->clock_in_at : $day?->clock_out_at;
        $note = $this->note($day, $isIn);
        if ($time === null && $note === null) {
            return null;
        }

        $event = $time === null ? null : $accepted->first(fn (AttendanceEvent $event) => $event->event_type === $type && $event->occurred_at->equalTo($time));
        $event ??= $time === null || $day?->source === AttendanceSource::Manual ? null
            : ($isIn ? $accepted->first(fn (AttendanceEvent $event) => $event->event_type === $type) : $accepted->last(fn (AttendanceEvent $event) => $event->event_type === $type));
        $areaChecked = $event !== null && $event->recorded_by === null && ! $event->isFieldDuty();
        $locationName = $event !== null
            ? ($event->isFieldDuty() ? ($event->field_duty['place'] ?? null) : $event->location?->name)
            : ($day?->source === AttendanceSource::Manual ? ($manual?->location?->name ?? $manual?->field_duty_place) : null);

        return [
            'event_id' => $event?->id,
            'time' => $time?->format('H:i'),
            'time_source' => $event?->time_source,
            'received_at' => LocalTime::isoInstant($event?->received_at),
            'sync_delay_minutes' => $event?->received_at === null ? null
                : max(0, (int) $event->occurred_at->diffInMinutes(LocalTime::wallClockOf($event->received_at), false)),
            'location_name' => $locationName,
            'latitude' => $event?->latitude,
            'longitude' => $event?->longitude,
            'distance_m' => $areaChecked ? $event->distance_m : null,
            'accuracy_m' => $areaChecked ? $event->accuracy_m : null,
            'inside_area' => $areaChecked ? (bool) $event->is_valid : null,
            'note' => $note,
        ];
    }

    /** @return array{code: string, minutes: int, label: string}|null */
    private function note(?AttendanceDay $day, bool $isIn): ?array
    {
        $code = match (true) {
            $day === null || $day->status_code === AttendanceCode::Absent => $isIn ? 'absent' : null,
            $day->status_code !== AttendanceCode::Work && $day->status_code !== AttendanceCode::DailyWorker => null,
            $isIn && $day->clock_in_at === null => null,
            $isIn => ($day->late_minutes ?? 0) > 0 ? 'late' : 'on_time',
            $day->clock_in_at !== null && $day->clock_out_at === null => 'no_clock_out',
            $day->clock_out_at === null => null,
            default => ($day->early_leave_minutes ?? 0) > 0 ? 'early_leave' : 'on_time',
        };
        if ($code === null) {
            return null;
        }

        $minutes = match ($code) {
            'late' => (int) $day->late_minutes,
            'early_leave' => (int) $day->early_leave_minutes,
            default => 0,
        };

        return ['code' => $code, 'minutes' => $minutes, 'label' => self::NOTE_LABELS[$code]];
    }

    /**
     * @param  Collection<int, AttendanceEvent>  $accepted
     * @return array{type: string, name: ?string}|null
     */
    private function recorder(Employee $employee, ?AttendanceDay $day, Collection $accepted, ?ManualAttendance $manual): ?array
    {
        return match ($day?->source) {
            null => null,
            AttendanceSource::Manual => [
                'type' => 'admin',
                'name' => $manual?->creator?->employee?->name ?? $manual?->creator?->name ?? $day->updater?->name,
            ],
            AttendanceSource::Supervisor => [
                'type' => 'supervisor',
                'name' => ($recorder = $accepted->first(fn (AttendanceEvent $event) => $event->recorded_by !== null)?->recorder)?->employee?->name ?? $recorder?->name,
            ],
            default => ['type' => 'self', 'name' => $employee->name],
        };
    }

    // ---------------------------------------------------------------------
    // Ringkasan
    // ---------------------------------------------------------------------

    /**
     * Absen bertanda pada baris-baris itu: { employee_id, date, status, category }.
     *
     * @return Collection<int, object>
     */
    private function reviewsOf(Collection $rows, string $from, string $to): Collection
    {
        $keys = $rows->map(fn ($row) => $row->employee_id.'|'.$row->work_date)->flip();

        return AttendanceEvent::query()
            ->with('review')
            ->has('review')
            ->whereIn('employee_id', $rows->pluck('employee_id')->unique()->all())
            ->whereDateBetween('work_date', $from, $to)
            ->get()
            ->filter(fn (AttendanceEvent $event) => isset($keys[$event->employee_id.'|'.$event->work_date->toDateString()]))
            ->map(fn (AttendanceEvent $event) => (object) [
                'employee_id' => $event->employee_id,
                'date' => $event->work_date->toDateString(),
                'status' => $event->review->status->value,
                'category' => match (true) {
                    in_array(AttendanceFlag::RejectedPeriodLocked->value, $event->review->flags, true) => 'rejected_period_locked',
                    in_array(AttendanceFlag::OutsideArea->value, $event->review->flags, true) => 'outside_area',
                    in_array(AttendanceFlag::Offline->value, $event->review->flags, true) => 'offline',
                    default => 'other',
                },
            ])
            ->values();
    }

    /**
     * Hitungan dasar sekumpulan baris (menandai $row->is_present).
     *
     * @return array<string, int|float|null>
     */
    private function tally(Collection $rows): array
    {
        $count = array_fill_keys([
            'scheduled', 'present', 'from_app', 'manual', 'on_time', 'late', 'late_minutes', 'early_leave', 'no_clock_out',
            'permit', 'sick', 'leave', 'without_notice',
        ], 0);

        foreach ($rows as $row) {
            $code = $row->status_code;
            $row->is_present = in_array($code, [AttendanceCode::Work->value, AttendanceCode::DailyWorker->value], true);
            if ($code === AttendanceCode::DayOff->value) {
                continue;
            }
            $count['scheduled']++;
            match ($code) {
                AttendanceCode::Permission->value => $count['permit']++,
                AttendanceCode::Sick->value => $count['sick']++,
                AttendanceCode::Leave->value => $count['leave']++,
                null, AttendanceCode::Absent->value => $count['without_notice']++,
                default => null,
            };
            if (! $row->is_present) {
                continue;
            }
            $count['present']++;
            if (in_array($row->source, [AttendanceSource::Mobile->value, AttendanceSource::Supervisor->value], true)) {
                $count['from_app']++;
            }
            if ($row->source === AttendanceSource::Manual->value) {
                $count['manual']++;
            }
            if ($row->clock_in_at !== null) {
                if ((int) $row->late_minutes > 0) {
                    $count['late']++;
                    $count['late_minutes'] += (int) $row->late_minutes;
                } else {
                    $count['on_time']++;
                }
            }
            if ((int) $row->early_leave_minutes > 0) {
                $count['early_leave']++;
            }
            if ($row->clock_in_at !== null && $row->clock_out_at === null) {
                $count['no_clock_out']++;
            }
        }

        $punctual = $count['on_time'] + $count['late'];

        return [
            ...$count,
            'absent' => $count['scheduled'] - $count['present'],
            'attendance_rate' => $count['scheduled'] === 0 ? 0.0 : round($count['present'] / $count['scheduled'] * 100, 1),
            'punctuality_rate' => $punctual === 0 ? 0.0 : round($count['on_time'] / $punctual * 100, 1),
            'avg_late_minutes' => $count['late'] === 0 ? 0 : (int) round($count['late_minutes'] / $count['late']),
        ];
    }

    /** @return array<string, int|float> */
    private function unitLine(array $tally, int $employees, int $unreviewed): array
    {
        return [
            'employees' => $employees,
            'present' => $tally['present'],
            'permit' => $tally['permit'],
            'sick' => $tally['sick'],
            'leave' => $tally['leave'],
            'attendance_rate' => $tally['attendance_rate'],
            'punctuality_rate' => $tally['punctuality_rate'],
            'late' => $tally['late'],
            'early_leave' => $tally['early_leave'],
            'absent' => $tally['absent'],
            'without_notice' => $tally['without_notice'],
            'unreviewed' => $unreviewed,
        ];
    }

    /**
     * 5 karyawan teratas tiap daftar peringkat.
     *
     * @param  Collection<string, Employee>  $employees
     * @return array<string, list<array<string, mixed>>>
     */
    private function ranking(Collection $rows, Collection $employees): array
    {
        $people = $rows->groupBy('employee_id')->map(function (Collection $group, string $employeeId) use ($employees) {
            $tally = $this->tally($group);
            $lastDate = $group->max('work_date');

            return [
                'employee_id' => $employeeId,
                'name' => $employees->get($employeeId)?->name ?? '',
                'last_date' => $lastDate,
                'tally' => $tally,
            ];
        })->filter(fn (array $person) => $person['tally']['scheduled'] > 0)->values();

        $identity = fn (array $person) => EmployeeIdentity::of($employees->get($person['employee_id']), $person['last_date']);

        return [
            'most_diligent' => $people
                ->sortBy([
                    fn ($a, $b) => $b['tally']['attendance_rate'] <=> $a['tally']['attendance_rate'],
                    fn ($a, $b) => $b['tally']['punctuality_rate'] <=> $a['tally']['punctuality_rate'],
                    fn ($a, $b) => $a['name'] <=> $b['name'],
                ])
                ->take(5)
                ->map(fn (array $person) => [
                    'employee' => $identity($person),
                    'attendance_rate' => $person['tally']['attendance_rate'],
                    'present_days' => $person['tally']['present'],
                    'scheduled_days' => $person['tally']['scheduled'],
                    'on_time_days' => $person['tally']['on_time'],
                ])->values()->all(),
            'needs_attention' => $people
                ->sortBy([
                    fn ($a, $b) => $a['tally']['attendance_rate'] <=> $b['tally']['attendance_rate'],
                    fn ($a, $b) => $a['name'] <=> $b['name'],
                ])
                ->take(5)
                ->map(fn (array $person) => [
                    'employee' => $identity($person),
                    'attendance_rate' => $person['tally']['attendance_rate'],
                    'present_days' => $person['tally']['present'],
                    'scheduled_days' => $person['tally']['scheduled'],
                    'absence_note' => $this->absenceNote($person['tally']),
                ])->values()->all(),
            'most_late' => $people
                ->filter(fn (array $person) => $person['tally']['late'] > 0)
                ->sortBy([
                    fn ($a, $b) => $b['tally']['late'] <=> $a['tally']['late'],
                    fn ($a, $b) => $b['tally']['avg_late_minutes'] <=> $a['tally']['avg_late_minutes'],
                    fn ($a, $b) => $a['name'] <=> $b['name'],
                ])
                ->take(5)
                ->map(fn (array $person) => [
                    'employee' => $identity($person),
                    'late_count' => $person['tally']['late'],
                    'avg_late_minutes' => $person['tally']['avg_late_minutes'],
                ])->values()->all(),
        ];
    }

    private function absenceNote(array $tally): ?string
    {
        $parts = array_filter([
            $tally['without_notice'] > 0 ? "{$tally['without_notice']} tanpa ket." : null,
            $tally['sick'] > 0 ? "{$tally['sick']} sakit" : null,
            $tally['permit'] > 0 ? "{$tally['permit']} izin" : null,
            $tally['leave'] > 0 ? "{$tally['leave']} cuti" : null,
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }
}
