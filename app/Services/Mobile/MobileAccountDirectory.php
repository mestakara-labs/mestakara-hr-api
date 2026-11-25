<?php

namespace App\Services\Mobile;

use App\Enums\AccountEventType;
use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\User;
use App\Models\UserAccountEvent;
use App\Models\UserDevice;
use App\Models\WorkGroupMember;
use App\Services\Employee\EmployeeIdentity;
use App\Support\LocalTime;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * DAFTAR AKUN & PERANGKAT (GET /mobile-accounts): SATU BARIS PER KARYAWAN, termasuk yang belum punya akun.
 *
 * Karyawan yang tampil: berstatus Aktif, atau sudah punya akun (mis. akun nonaktif). Admin Sub Unit: hanya karyawan
 * yang bertugas di sub unitnya hari ini (SubUnitAccess).
 */
class MobileAccountDirectory
{
    public const FILTERS = ['casual_without_account', 'never_logged_in', 'has_pending_events', 'inactive'];

    public const CAPABILITY_FILTERS = ['clock_self', 'clock_subordinates', 'approve'];

    public function __construct(
        private SubUnitAccess $access,
        private SupervisorTree $tree,
        private MobileCapabilities $capabilities,
        private EmployeeContext $context,
    ) {}

    /**
     * @param  array{search?: ?string, filter?: ?string, employment_status?: ?string, sub_unit_id?: ?string, capability?: ?string}  $filters
     * @return Builder<Employee>
     */
    public function query(array $filters): Builder
    {
        $query = Employee::query()
            ->where(fn (Builder $visible) => $visible
                ->where('active_status', EmployeeActiveStatus::Active->value)
                ->orWhereHas('user'));
        $this->access->scopeEmployees($query);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(fn (Builder $inner) => $inner
                ->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(nik) LIKE ?', [$like])
                ->orWhereRaw('LOWER(registration_number) LIKE ?', [$like])
                ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                ->orWhereHas('user', fn (Builder $user) => $user
                    ->whereRaw('LOWER(username) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])));
        }

        if (filled($filters['employment_status'] ?? null)) {
            $query->where('employment_status', $filters['employment_status']);
        }

        if (filled($filters['sub_unit_id'] ?? null)) {
            $day = LocalTime::today()->toDateString();
            $query->whereHas('assignments', fn (Builder $assignments) => $assignments
                ->where('sub_unit_id', $filters['sub_unit_id'])
                ->whereDate('start_date', '<=', $day)
                ->where(fn (Builder $end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $day)));
        }

        match ($filters['filter'] ?? null) {
            'casual_without_account' => $query
                ->where('employment_status', EmploymentStatus::Casual->value)
                ->where('active_status', EmployeeActiveStatus::Active->value)
                ->whereDoesntHave('user'),
            'never_logged_in' => $query->whereHas('user', fn (Builder $user) => $user
                ->where('is_active', true)
                ->whereDoesntHave('devices')),
            'has_pending_events' => $query->whereHas('user.devices', fn (Builder $devices) => $devices
                ->whereNull('unbound_at')
                ->where('pending_events_count', '>', 0)),
            'inactive' => $query->whereHas('user', fn (Builder $user) => $user->where('is_active', false)),
            default => null,
        };

        if (filled($filters['capability'] ?? null)) {
            $query->whereKey($this->employeeIdsWithCapability($filters['capability']));
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /** Relasi yang dibutuhkan row(). */
    public static function relations(): array
    {
        return ['user.boundDevice', 'user.lastUnboundDevice', ...EmployeeIdentity::RELATIONS];
    }

    /**
     * Satu baris daftar.
     *
     * @return array<string, mixed>
     */
    public function row(Employee $employee): array
    {
        $user = $employee->user;
        $main = $this->context->mainAssignment($employee);
        $capabilities = $this->capabilities->of($employee);
        $device = $user?->boundDevice;
        $lastUnbound = $user?->lastUnboundDevice;

        return [
            // Bentuk seragam desain v2 (Bagian A) + active_status & sub_unit_name (bentuk lama, tetap dikirim).
            'employee' => [
                ...EmployeeIdentity::of($employee),
                'active_status' => $employee->active_status,
                'sub_unit_name' => $main?->subUnit?->name,
            ],
            'account' => $user === null ? null : [
                'id' => $user->id,
                'email' => $user->email,
                'username' => $user->username,
                'has_web_access' => $user->hasWebAccess(),
                'status' => MobileAccountService::statusOf($user)->value,
                'last_login_at' => $user->last_login_at?->toIso8601String(),
            ],
            'capabilities' => $capabilities,
            'device' => $device === null ? null : [
                'name' => $device->name,
                'bound_at' => $device->bound_at->toIso8601String(),
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            ],
            'last_unbound' => $lastUnbound === null ? null : [
                'device_name' => $lastUnbound->name,
                'unbound_at' => $lastUnbound->unbound_at->toIso8601String(),
            ],
            'pending_events' => $device === null || $device->pending_events_count === null ? null : [
                'count' => $device->pending_events_count,
                'reported_at' => $device->pending_reported_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * Ringkasan di atas daftar (cakupan sub unit ikut berlaku).
     *
     * Field desain v2: active_by_status, inactive_accounts, casual, devices, needs_help.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $employees = fn () => $this->access->scopeEmployees(Employee::query());
        $users = fn () => User::query()->whereNotNull('employee_id')->whereIn('employee_id', $employees()->select('id'));
        $boundDevices = fn () => UserDevice::query()->whereNull('unbound_at')->whereIn('user_id', $users()->where('is_active', true)->select('id'));

        return [
            ...$this->legacySummary($employees, $users, $boundDevices),
            'active_by_status' => $this->activeByStatus($employees),
            'inactive_accounts' => $users()->where('is_active', false)->count(),
            'casual' => $this->casualReadiness($employees),
            'devices' => $this->devices($users, $boundDevices),
            'needs_help' => $this->needsHelp($users, $boundDevices),
        ];
    }

    /** @return array{active_accounts: int, active_employees: int, casual_without_account: int, bound_devices: int, never_logged_in: int, pending_events: array{count: int, devices: int}} */
    private function legacySummary(\Closure $employees, \Closure $users, \Closure $boundDevices): array
    {
        return [
            'active_accounts' => $users()->where('is_active', true)->count(),
            'active_employees' => $employees()->where('active_status', EmployeeActiveStatus::Active->value)->count(),
            'casual_without_account' => $employees()
                ->where('active_status', EmployeeActiveStatus::Active->value)
                ->where('employment_status', EmploymentStatus::Casual->value)
                ->whereDoesntHave('user')
                ->count(),
            'bound_devices' => $boundDevices()->count(),
            'never_logged_in' => $users()->where('is_active', true)->whereDoesntHave('devices')->count(),
            'pending_events' => [
                'count' => (int) $boundDevices()->sum('pending_events_count'),
                'devices' => $boundDevices()->where('pending_events_count', '>', 0)->count(),
            ],
        ];
    }

    /**
     * Akun berstatus "active" (aktif + HP terikat) per status kepegawaian, terbanyak dulu.
     *
     * @return list<array{label: ?string, count: int}>
     */
    private function activeByStatus(\Closure $employees): array
    {
        return $employees()
            ->whereHas('user', fn (Builder $user) => $user->where('is_active', true)->whereHas('devices', fn (Builder $devices) => $devices->whereNull('unbound_at')))
            ->groupBy('employment_status')
            ->selectRaw('employment_status, COUNT(*) as total')
            ->get()
            // Karyawan tanpa status kepegawaian = satu grup berlabel null ("Belum diisi" di FE).
            ->map(fn (Employee $row) => ['label' => $row->employment_status === null || $row->employment_status === '' ? null : (string) $row->employment_status, 'count' => (int) $row->getAttribute('total')])
            ->sortBy([['count', 'desc'], ['label', 'asc']])
            ->values()
            ->all();
    }

    /** @return array{total: int, ready: int, never_logged_in: int, without_account: int, in_groups_without_location: int} */
    private function casualReadiness(\Closure $employees): array
    {
        $casual = fn () => $employees()
            ->where('employment_status', EmploymentStatus::Casual->value)
            ->where('active_status', EmployeeActiveStatus::Active->value);
        $today = LocalTime::today()->toDateString();
        $groupsWithLocation = AttendanceLocation::query()->active()->join('work_group_locations', 'work_group_locations.attendance_location_id', '=', 'attendance_locations.id')
            ->select('work_group_locations.work_group_id');
        $activeMemberships = fn () => WorkGroupMember::query()
            ->whereDate('start_date', '<=', $today)
            ->where(fn (Builder $end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $today));
        $coveredIds = $activeMemberships()->whereIn('work_group_id', $groupsWithLocation)->select('employee_id');

        return [
            'total' => $casual()->count(),
            'ready' => $casual()->whereHas('user', fn (Builder $user) => $user->where('is_active', true)
                ->whereHas('devices', fn (Builder $devices) => $devices->whereNull('unbound_at')))->count(),
            'never_logged_in' => $casual()->whereHas('user', fn (Builder $user) => $user->where('is_active', true)->whereDoesntHave('devices'))->count(),
            'without_account' => $casual()->whereDoesntHave('user')->count(),
            'in_groups_without_location' => $casual()
                ->whereIn('id', $activeMemberships()->select('employee_id'))
                ->whereNotIn('id', $coveredIds)
                ->count(),
        ];
    }

    /** @return array{android_14_plus: int, android_11_13: int, android_10_below: int, outdated_app: int, min_app_version: string, changed_this_month: int} */
    private function devices(\Closure $users, \Closure $boundDevices): array
    {
        $minVersion = (string) config('hr.mobile.min_app_version', '1.0.3');
        $counts = ['android_14_plus' => 0, 'android_11_13' => 0, 'android_10_below' => 0, 'outdated_app' => 0];
        foreach ($boundDevices()->get(['os_version', 'app_version']) as $device) {
            if (preg_match('/(\d+)/', (string) $device->os_version, $match) === 1) {
                $major = (int) $match[1];
                $counts[match (true) {
                    $major >= 14 => 'android_14_plus',
                    $major >= 11 => 'android_11_13',
                    default => 'android_10_below',
                }]++;
            }
            if (filled($device->app_version) && version_compare((string) $device->app_version, $minVersion, '<')) {
                $counts['outdated_app']++;
            }
        }

        return [
            ...$counts,
            'min_app_version' => $minVersion,
            'changed_this_month' => UserAccountEvent::query()
                ->where('event', AccountEventType::DeviceUnbound->value)
                ->where('created_at', '>=', LocalTime::today()->startOfMonth())
                ->whereIn('user_id', $users()->select('id'))
                ->distinct()
                ->count('user_id'),
        ];
    }

    /** @return array{total: int, not_logged_in_7_days: int, awaiting_device: int, pending_events: int} */
    private function needsHelp(\Closure $users, \Closure $boundDevices): array
    {
        $notLoggedIn = $users()->where('is_active', true)->whereDoesntHave('devices')
            ->where('created_at', '<', now()->subDays(7))->pluck('id');
        $awaiting = $users()->where('is_active', true)
            ->whereDoesntHave('devices', fn (Builder $devices) => $devices->whereNull('unbound_at'))
            ->whereHas('devices', fn (Builder $devices) => $devices->whereNotNull('unbound_at'))
            ->pluck('id');
        $pending = $boundDevices()->where('pending_events_count', '>', 0)->pluck('user_id');

        return [
            'total' => $notLoggedIn->merge($awaiting)->merge($pending)->unique()->count(),
            'not_logged_in_7_days' => $notLoggedIn->count(),
            'awaiting_device' => $awaiting->count(),
            'pending_events' => $pending->unique()->count(),
        ];
    }

    /** @return list<string> id karyawan yang punya kemampuan itu hari ini */
    private function employeeIdsWithCapability(string $capability): array
    {
        $today = LocalTime::today();
        $active = Employee::query()->where('active_status', EmployeeActiveStatus::Active->value);

        return match ($capability) {
            'clock_self' => (clone $active)->where('employment_status', EmploymentStatus::Casual->value)->pluck('id')->all(),
            'clock_subordinates' => $this->activeAmong(array_keys($this->tree->supervisorIdSetOf(
                (clone $active)->where('employment_status', EmploymentStatus::Casual->value)->pluck('id')->all(), $today,
            ))),
            'approve' => $this->activeAmong(array_keys($this->tree->supervisorIdSetOf((clone $active)->pluck('id')->all(), $today))),
            default => [],
        };
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function activeAmong(array $ids): array
    {
        return $ids === [] ? [] : Employee::query()->whereKey($ids)->where('active_status', EmployeeActiveStatus::Active->value)->pluck('id')->all();
    }
}
