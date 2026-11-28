<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\Ability;
use App\Enums\AttendanceEventType;
use App\Enums\AttendanceSource;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\EmployeeActiveStatus;
use App\Enums\PayrollPeriodStatus;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Api\V1\Payroll\PayrollExportController;
use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\ManualAttendance;
use App\Models\PayrollPeriod;
use App\Models\Schedule;
use App\Models\SelfServiceRequest;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\AttendanceRecords;
use App\Services\Attendance\ManualAttendanceService;
use App\Services\Audit\AuditLogger;
use App\Services\Mobile\AreaCheck;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\ShiftWindow;
use App\Services\Payroll\PayrollData;
use App\Services\SelfService\OvertimeSubmission;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use App\Support\SubUnitAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * PANEL ADMIN DI APLIKASI (Admin Sub Unit & Superadmin, desain mobile 28 Nov 2026). Akun berperan web yang login di
 * aplikasi memakai token aplikasinya; hak akses = ability perannya (sama dengan web), cakupan sub unit = SubUnitAccess.
 * Data lain (rekap daftar hadir, approval, rekap lembur) memakai endpoint web yang sama di bawah /mobile/admin/*.
 *
 *   GET  /mobile/admin/overview?date=                 Beranda panel: hitungan hari ini total & per sub unit, menunggu approval
 *   GET  /mobile/admin/clock-candidates?clock_type=in|out&status=pending|all&search=&sub_unit_id=&page=&per_page=
 *   POST /mobile/admin/clock  { clock_type, employee_ids[], latitude, longitude, accuracy_m, reason }  waktu = sekarang
 *   GET  /mobile/admin/payroll-recap?period=YYYY-MM   Rekap Upah per sub unit (upah.kelola, dicatat di log audit)
 *   GET  /mobile/admin/payroll-recap/pdf?period=&employee_category=casual|daily_worker&group_by=   Daftar Upah PDF
 *                                                     (upah.kelola, dicatat di log audit)
 */
class MobileAdminController extends Controller
{
    /**
     * Beranda panel admin
     *
     * today: present (hadir), late (terlambat), permit_sick (izin + sakit + cuti), not_clocked (terjadwal belum ada
     * absen / mangkir), outside_area (absen luar area belum ditinjau). employees = karyawan aktif dalam cakupan.
     * pending = menunggu keputusan akun ini (null bila tidak punya hak approval).
     */
    public function overview(Request $request, AttendanceRecords $records): JsonResponse
    {
        $input = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $user = $request->user();
        $date = $input['date'] ?? LocalTime::today()->toDateString();
        $summary = $records->summary(['date_from' => $date, 'date_to' => $date, 'sub_unit_id' => null, 'work_group_id' => null]);
        $headcount = $this->headcountBySubUnit($date);
        $lines = collect($summary['by_sub_unit'])->keyBy('id');
        $line = fn (array $unit) => [
            'present' => $unit['present'] ?? 0,
            'late' => $unit['late'] ?? 0,
            'permit_sick' => ($unit['permit'] ?? 0) + ($unit['sick'] ?? 0) + ($unit['leave'] ?? 0),
            'permit' => $unit['permit'] ?? 0,
            'sick' => $unit['sick'] ?? 0,
            'leave' => $unit['leave'] ?? 0,
            'not_clocked' => $unit['without_notice'] ?? 0,
        ];
        $subUnits = SubUnit::query()->whereKey($headcount->keys()->merge($lines->keys())->unique()->all())->orderBy('name')->get();

        return MobileResponse::ok([
            'date' => $date,
            'role' => $user->role?->value,
            'sub_unit' => $user->subUnit === null ? null : ['id' => $user->subUnit->id, 'name' => $user->subUnit->name],
            'sub_unit_count' => $subUnits->count(),
            'employee_count' => $headcount->sum(),
            'today' => [...$line($summary['unit_total']), 'outside_area' => $summary['needs_review']['outside_area']],
            'by_sub_unit' => $subUnits->map(fn (SubUnit $subUnit) => [
                'id' => $subUnit->id,
                'name' => $subUnit->name,
                'employees' => $headcount->get($subUnit->id, 0),
                ...$line($lines->get($subUnit->id, [])),
            ])->values(),
            'pending' => [
                'leave_requests' => $user->hasAbility(Ability::SelfServiceVerify) ? $this->pendingHr(false) : null,
                'overtime_requests' => $user->hasAbility(Ability::OvertimeApproval) ? $this->pendingHr(true) : null,
            ],
        ]);
    }

    /**
     * Karyawan untuk Absenkan Karyawan
     *
     * Karyawan aktif dalam cakupan hari ini. status: pending = belum absen masuk (clock_type=in) / sudah masuk belum
     * pulang (clock_type=out); all = semua. Baris terkunci (locked) dengan lock_reason: already_clocked (sudah absen
     * jenis itu, lihat recorded_by), on_leave, period_locked. counts: not_clocked_in, not_clocked_out, all.
     */
    public function clockCandidates(Request $request, ManualAttendanceService $manual, EmployeeContext $context): JsonResponse
    {
        $input = $request->validate([
            'clock_type' => ['required', 'in:in,out'],
            'status' => ['nullable', 'in:pending,all'],
            'search' => ['nullable', 'string', 'max:100'],
            'sub_unit_id' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $access = app(SubUnitAccess::class);
        if (filled($input['sub_unit_id'] ?? null)) {
            $access->ensureSubUnit($input['sub_unit_id']);
        }
        $today = LocalTime::today();
        $date = $today->toDateString();
        $isIn = $input['clock_type'] === 'in';

        $employees = $this->employeesInScope($date, $input['sub_unit_id'] ?? null, $input['search'] ?? null);
        $days = AttendanceDay::query()->whereIn('employee_id', $employees->modelKeys())->whereDate('date', $date)->get()->keyBy('employee_id');
        $countIn = $employees->filter(fn (Employee $employee) => $days->get($employee->id)?->clock_in_at === null)->count();
        $countOut = $employees->filter(fn (Employee $employee) => $days->get($employee->id)?->clock_in_at !== null && $days->get($employee->id)->clock_out_at === null)->count();

        $filtered = ($input['status'] ?? 'pending') === 'all' ? $employees : $employees->filter(function (Employee $employee) use ($days, $isIn) {
            $day = $days->get($employee->id);

            return $isIn ? $day?->clock_in_at === null : ($day?->clock_in_at !== null && $day->clock_out_at === null);
        })->values();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $slice = $filtered->slice(($page - 1) * $perPage, $perPage)->values();

        $sliceIds = $slice->modelKeys();
        $schedules = Schedule::query()->with('shift')->whereIn('employee_id', $sliceIds)->whereDate('work_date', $date)->whereNotNull('shift_id')->get()->keyBy('employee_id');
        $recorders = $this->recorders($sliceIds, $date, $days);
        $groups = $this->groupNames($sliceIds, $date);
        $now = LocalTime::now();

        return MobileResponse::ok([
            'date' => $date,
            'clock_type' => $input['clock_type'],
            'counts' => ['not_clocked_in' => $countIn, 'not_clocked_out' => $countOut, 'all' => $employees->count()],
            'items' => $slice->map(function (Employee $employee) use ($days, $schedules, $recorders, $groups, $manual, $context, $date, $isIn, $now, $today) {
                $day = $days->get($employee->id);
                $schedule = $schedules->get($employee->id);
                $blocked = $manual->blockedReason($employee->id, $date, $day);
                $done = $isIn ? $day?->clock_in_at : $day?->clock_out_at;
                $recorder = $recorders[$employee->id][$isIn ? 'in' : 'out'] ?? null;
                $lock = match (true) {
                    $done !== null => 'already_clocked',
                    $blocked === 'on_leave', $blocked === 'period_locked' => $blocked,
                    default => null,
                };
                $window = $schedule?->shift === null ? null : ShiftWindow::window($schedule, $isIn ? AttendanceEventType::ClockIn : AttendanceEventType::ClockOut);
                $main = $context->mainAssignment($employee, $today);

                return [
                    'employee_id' => $employee->id,
                    'name' => $employee->name,
                    'initials' => OvertimeSubmission::initials($employee->name),
                    'nik' => $employee->nik ?? $employee->registration_number,
                    'position_title' => $main?->position?->title,
                    'sub_unit_name' => $main?->subUnit?->name,
                    'work_group_name' => $groups[$employee->id] ?? null,
                    'employment_status' => $employee->employment_status,
                    'clock_in_at' => $day?->clock_in_at?->format('H:i'),
                    'clock_out_at' => $day?->clock_out_at?->format('H:i'),
                    'recorded_by' => $recorder,
                    'locked' => $lock !== null,
                    'lock_reason' => $lock,
                    'lock_label' => match ($lock) {
                        'already_clocked' => $recorder === null ? 'Sudah absen · '.$done->format('H:i') : match ($recorder['kind']) {
                            'supervisor' => "Diabsenkan atasan ({$recorder['name']}) · ".$done->format('H:i'),
                            'admin' => "Diabsenkan admin ({$recorder['name']}) · ".$done->format('H:i'),
                            default => 'Sudah absen sendiri · '.$done->format('H:i'),
                        },
                        'on_leave' => 'Izin / sakit / cuti hari ini',
                        'period_locked' => 'Periode upah dikunci',
                        default => null,
                    },
                    'window' => $window === null ? null : [
                        'open' => $window[0]->format('H:i'),
                        'close' => $window[1]->format('H:i'),
                        'is_open' => $now->betweenIncluded($window[0], $window[1]),
                    ],
                ];
            })->values(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $filtered->count()],
        ]);
    }

    /**
     * Absenkan karyawan (waktu = sekarang)
     *
     * Dicatat sebagai absen manual mode "mobile_admin" dengan GPS HP admin dan alasan (wajib), masuk log audit.
     * Karyawan yang sudah absen jenis itu (sendiri / atasan / admin), izin-sakit-cuti, atau periodenya dikunci dilewati.
     * Hasil: { at, location, created: [{employee_id, name}], skipped: [{employee_id, name, reason}] }.
     */
    public function clock(Request $request, ManualAttendanceService $manual, AreaCheck $area): JsonResponse
    {
        $input = $request->validate([
            'clock_type' => ['required', 'in:in,out'],
            'employee_ids' => ['required', 'array', 'min:1', 'max:200'],
            'employee_ids.*' => ['string'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], ['reason.required' => 'Alasan wajib diisi', 'reason.min' => 'Alasan minimal 5 karakter']);
        $access = app(SubUnitAccess::class);
        $now = LocalTime::now();
        $date = $now->toDateString();
        $isIn = $input['clock_type'] === 'in';
        $time = $now->format('H:i');

        $employees = Employee::query()->whereKey(array_unique($input['employee_ids']))->get()->keyBy('id');
        $days = AttendanceDay::query()->whereIn('employee_id', $employees->keys())->whereDate('date', $date)->get()->keyBy('employee_id');
        $entries = [];
        $skipped = [];
        foreach (array_unique($input['employee_ids']) as $id) {
            $employee = $employees->get($id);
            if ($employee === null || ! $access->canAccessEmployeeOn($employee, $date)) {
                $skipped[] = ['employee_id' => $id, 'name' => $employee?->name, 'reason' => 'not_found'];

                continue;
            }
            $day = $days->get($id);
            if (($isIn ? $day?->clock_in_at : $day?->clock_out_at) !== null) {
                $skipped[] = ['employee_id' => $id, 'name' => $employee->name, 'reason' => 'already_clocked'];

                continue;
            }
            $entries[] = ['employee_id' => $id, 'clock_type' => $isIn ? 'in_only' : 'out_only', 'clock_in' => $isIn ? $time : null, 'clock_out' => $isIn ? null : $time];
        }

        $locations = AttendanceLocation::query()->where('is_active', true)->get();
        $spot = $area->check($locations, (float) $input['latitude'], (float) $input['longitude'], (float) ($input['accuracy_m'] ?? 0));
        $result = $entries === [] ? ['created' => [], 'skipped' => [], 'failed' => []] : $manual->store([
            'mode' => 'mobile_admin',
            'date' => $date,
            'work_group_id' => null,
            'location_mode' => 'work_location',
            'location_id' => $spot['inside'] ? $spot['location']?->id : null,
            'field_duty_place' => null,
            'latitude' => (float) $input['latitude'],
            'longitude' => (float) $input['longitude'],
            'accuracy_m' => isset($input['accuracy_m']) ? (int) round((float) $input['accuracy_m']) : null,
            'reason' => trim($input['reason']),
            'note' => null,
        ], $entries, null, $request->user());

        $name = fn (string $id) => $employees->get($id)?->name;

        return MobileResponse::ok([
            'at' => LocalTime::iso($now),
            'clock_type' => $input['clock_type'],
            'location' => ['name' => $spot['location']?->name, 'inside' => $spot['inside'], 'distance_m' => $spot['distance_m']],
            'created' => array_map(fn (array $item) => ['employee_id' => $item['employee_id'], 'name' => $name($item['employee_id']), 'manual_attendance_id' => $item['id']], $result['created']),
            'skipped' => [
                ...$skipped,
                ...array_map(fn (array $item) => ['employee_id' => $item['employee_id'], 'name' => $name($item['employee_id']), 'reason' => $item['reason']], $result['skipped']),
                ...array_map(fn (array $item) => ['employee_id' => $item['employee_id'], 'name' => $name($item['employee_id']), 'reason' => 'failed', 'message' => $item['message'] ?? null], $result['failed']),
            ],
        ]);
    }

    /**
     * Rekap Upah per sub unit
     *
     * Total dibayarkan (net), upah pokok, lembur, potongan; per sub unit jumlah karyawan & net. Setiap akses dicatat
     * di log audit.
     */
    public function payrollRecap(Request $request): JsonResponse
    {
        $period = $this->period($request);
        $rows = collect(PayrollData::load($period)->rows);
        $locked = PayrollPeriod::query()->where('period', $period->period)->where('status', PayrollPeriodStatus::Locked)->exists();
        AuditLogger::record(AuditAction::Viewed, AuditEntity::PayrollPeriod, $period->period, "Rekap Upah {$period->label()} (aplikasi)", []);

        return MobileResponse::ok([
            'period' => $period->period,
            'is_locked' => $locked,
            'employees' => $rows->count(),
            'net' => $rows->sum('net'),
            'base_pay' => $rows->sum('base_pay'),
            'overtime_pay' => $rows->sum('overtime_pay'),
            'deductions' => $rows->sum('deductions_total'),
            'gross' => $rows->sum('gross'),
            'by_sub_unit' => $rows->groupBy(fn (array $row) => $row['sub_unit_name'] ?? '-')
                ->map(fn (Collection $group, string $name) => [
                    'name' => $name === '-' ? null : $name,
                    'employees' => $group->count(),
                    'net' => $group->sum('net'),
                    'base_pay' => $group->sum('base_pay'),
                    'overtime_pay' => $group->sum('overtime_pay'),
                    'deductions' => $group->sum('deductions_total'),
                ])->sortBy('name')->values(),
        ]);
    }

    /**
     * Unduh Daftar Upah (PDF)
     *
     * Sama dengan GET /payroll/export?document=daftar_upah&format=pdf (employee_category bawaan casual, group_by bawaan
     * payroll_group); aksesnya dicatat di log audit.
     */
    public function payrollPdf(Request $request): Response
    {
        $period = $this->period($request);
        AuditLogger::record(AuditAction::Downloaded, AuditEntity::PayrollPeriod, $period->period, "Daftar Upah {$period->label()} PDF (aplikasi)", []);
        $request->query->add(['document' => 'daftar_upah', 'format' => 'pdf', 'employee_category' => $request->query('employee_category', 'casual')]);

        return app()->call([app(PayrollExportController::class), '__invoke']);
    }

    private function period(Request $request): AttendancePeriod
    {
        $input = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        if ($input['period'] > LocalTime::today()->format('Y-m')) {
            throw new MobileException(422, 'Periode maksimal bulan berjalan.', 'validation_failed');
        }

        return new AttendancePeriod($input['period']);
    }

    /** Pengajuan menunggu Superadmin (pending_hr) dalam cakupan: lembur atau selain lembur. */
    private function pendingHr(bool $overtime): int
    {
        $access = app(SubUnitAccess::class);

        return SelfServiceRequest::query()
            ->with('employee.assignments')
            ->where('status', SelfServiceStatus::PendingHr->value)
            ->when($overtime, fn ($query) => $query->where('type', SelfServiceType::Overtime->value), fn ($query) => $query->where('type', '!=', SelfServiceType::Overtime->value))
            ->get()
            ->filter(fn (SelfServiceRequest $item) => ! $access->isLimited() || $access->canAccessEmployeeOn($item->employee, $item->start_date))
            ->count();
    }

    /**
     * Karyawan aktif per sub unit (penugasan utama yang berjalan pada tanggal itu), dalam cakupan akun.
     *
     * @return Collection<string, int>
     */
    private function headcountBySubUnit(string $date): Collection
    {
        return $this->employeesInScope($date, null, null)
            ->groupBy(fn (Employee $employee) => $employee->mainAssignment(Carbon::parse($date))?->sub_unit_id ?? '')
            ->reject(fn (Collection $group, string $id) => $id === '')
            ->map(fn (Collection $group) => $group->count());
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, Employee> */
    private function employeesInScope(string $date, ?string $subUnitId, ?string $search): \Illuminate\Database\Eloquent\Collection
    {
        $access = app(SubUnitAccess::class);

        return $access->scopeEmployees(Employee::query())
            ->with('assignments.position', 'assignments.subUnit')
            ->where('active_status', EmployeeActiveStatus::Active->value)
            ->when($subUnitId !== null, fn ($query) => $query->whereHas('assignments', fn ($assignments) => $assignments
                ->where('sub_unit_id', $subUnitId)
                ->whereDate('start_date', '<=', $date)
                ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $date))))
            ->when($search !== null && $search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('name', 'like', "%{$search}%")
                ->orWhere('nik', 'like', "%{$search}%")
                ->orWhere('registration_number', 'like', "%{$search}%")
                ->orWhereHas('workGroupMemberships.workGroup', fn ($group) => $group->where('name', 'like', "%{$search}%"))))
            ->orderBy('name')
            ->get();
    }

    /**
     * Siapa yang mencatat absen masuk / pulang hari itu: self | supervisor | admin | import, beserta nama.
     *
     * @param  list<string>  $employeeIds
     * @param  Collection<string, AttendanceDay>  $days
     * @return array<string, array{in?: array{kind: string, name: ?string}, out?: array{kind: string, name: ?string}}>
     */
    private function recorders(array $employeeIds, string $date, Collection $days): array
    {
        $events = AttendanceEvent::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('work_date', $date)
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->get()
            ->groupBy('employee_id');
        $recorderNames = User::query()->with('employee')->whereKey($events->flatten()->pluck('recorded_by')->filter()->unique()->all())->get()
            ->mapWithKeys(fn (User $user) => [$user->id => $user->employee?->name ?? $user->name]);
        $manuals = ManualAttendance::query()->with('creator.employee')->whereIn('employee_id', $employeeIds)->whereDate('date', $date)->whereNull('cancelled_at')->get()->groupBy('employee_id');

        $result = [];
        foreach ($employeeIds as $id) {
            $day = $days->get($id);
            foreach (['in' => AttendanceEventType::ClockIn, 'out' => AttendanceEventType::ClockOut] as $side => $type) {
                if (($side === 'in' ? $day?->clock_in_at : $day?->clock_out_at) === null) {
                    continue;
                }
                $event = $events->get($id)?->first(fn (AttendanceEvent $event) => $event->event_type === $type);
                $manualRow = $manuals->get($id)?->first(fn (ManualAttendance $row) => ($side === 'in' ? $row->clock_in : $row->clock_out) !== null);
                $result[$id][$side] = match (true) {
                    $event !== null && $event->recorded_by !== null => ['kind' => 'supervisor', 'name' => $recorderNames[$event->recorded_by] ?? null],
                    $event !== null => ['kind' => 'self', 'name' => null],
                    $manualRow !== null => ['kind' => 'admin', 'name' => $manualRow->creator?->employee?->name ?? $manualRow->creator?->name],
                    $day->source === AttendanceSource::Supervisor => ['kind' => 'supervisor', 'name' => null],
                    $day->source === AttendanceSource::Mobile => ['kind' => 'self', 'name' => null],
                    $day->source === AttendanceSource::Manual => ['kind' => 'admin', 'name' => null],
                    default => ['kind' => 'import', 'name' => null],
                };
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, string>
     */
    private function groupNames(array $employeeIds, string $date): array
    {
        return DB::table('work_group_members')
            ->join('work_groups', 'work_groups.id', '=', 'work_group_members.work_group_id')
            ->whereIn('work_group_members.employee_id', $employeeIds)
            ->whereDate('work_group_members.start_date', '<=', $date)
            ->where(fn ($query) => $query->whereNull('work_group_members.end_date')->orWhereDate('work_group_members.end_date', '>=', $date))
            ->orderBy('work_groups.name')
            ->get(['work_group_members.employee_id', 'work_groups.name'])
            ->groupBy('employee_id')
            ->map(fn ($rows) => $rows->pluck('name')->unique()->implode(', '))
            ->all();
    }
}
