<?php

namespace App\Services\Mobile;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Models\User;
use App\Models\UserDevice;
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
        return ['user.boundDevice', 'user.lastUnboundDevice', 'assignments.position', 'assignments.subUnit'];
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
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
                'nik' => $employee->nik,
                'registration_number' => $employee->registration_number,
                'employment_status' => $employee->employment_status,
                'active_status' => $employee->active_status,
                'position_title' => $main?->position?->title,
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
     * @return array{active_accounts: int, active_employees: int, casual_without_account: int, bound_devices: int, never_logged_in: int, pending_events: array{count: int, devices: int}}
     */
    public function summary(): array
    {
        $employees = fn () => $this->access->scopeEmployees(Employee::query());
        $users = fn () => User::query()->whereNotNull('employee_id')->whereIn('employee_id', $employees()->select('id'));
        $boundDevices = fn () => UserDevice::query()->whereNull('unbound_at')->whereIn('user_id', $users()->where('is_active', true)->select('id'));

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
