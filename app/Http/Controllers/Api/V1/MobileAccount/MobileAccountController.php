<?php

namespace App\Http\Controllers\Api\V1\MobileAccount;

use App\Enums\Ability;
use App\Enums\AttendanceCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\MobileAccount\MobileAccountIndexRequest;
use App\Http\Requests\MobileAccount\MobileAccountRequest;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\User;
use App\Models\UserAccountEvent;
use App\Services\Mobile\EmployeeContext;
use App\Services\Mobile\MobileAccountDirectory;
use App\Services\Mobile\MobileAccountService;
use App\Services\Mobile\MobileTokenService;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use App\Support\SubUnitAccess;
use App\Support\TableWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Menu AKUN & PERANGKAT (web admin, Bagian A). Satu akun per karyawan; akun tanpa peran = hanya aplikasi mobile.
 *
 *   GET  /mobile-accounts                         daftar per karyawan (akun.mobile.lihat)
 *   GET  /mobile-accounts/summary                 ringkasan
 *   GET  /mobile-accounts/export                  file Excel daftar (query sama dengan daftar)
 *   GET  /mobile-accounts/{user}                  detail akun
 *   POST /mobile-accounts                         buat akun (akun-mobile.kelola)
 *   POST /mobile-accounts/bulk                    buat akun massal, kata sandi acak (akun-mobile.kelola)
 *   PUT  /mobile-accounts/{user}                  ubah username (akun-mobile.kelola)
 *   POST /mobile-accounts/{user}/reset-password   reset sandi + lepas HP + cabut token (akun-mobile.bantu)
 *   POST /mobile-accounts/{user}/unbind-device    lepas ikatan HP + cabut token (akun-mobile.bantu)
 *   POST /mobile-accounts/{user}/revoke-tokens    cabut token (akun-mobile.bantu)
 *
 * Admin Sub Unit: hanya karyawan yang bertugas di sub unitnya hari ini (403). Akun BERPERAN web hanya boleh dibantu
 * oleh pemilik akun.kelola (Admin SDM).
 */
class MobileAccountController extends Controller
{
    public function __construct(private MobileAccountService $accounts) {}

    /**
     * Daftar Akun & Perangkat
     *
     * Satu baris per karyawan (termasuk yang belum punya akun). per_page=all = semua baris.
     */
    public function index(MobileAccountIndexRequest $request, MobileAccountDirectory $directory): JsonResponse
    {
        $query = $directory->query($request->filters())->with(MobileAccountDirectory::relations());

        return ApiResponse::success(
            Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (Employee $employee) => $directory->row($employee)),
            'Daftar akun & perangkat.',
        );
    }

    /**
     * Ekspor Akun & Perangkat (Excel)
     *
     * Kolom sama dengan tabel web, query sama dengan daftar (tanpa paginasi). Mengirim file .xlsx; nama file di header
     * Content-Disposition.
     */
    public function export(MobileAccountIndexRequest $request, MobileAccountDirectory $directory): BinaryFileResponse
    {
        $statusLabels = [
            'active' => 'Aktif', 'never_logged_in' => 'Belum Pernah Login', 'awaiting_device' => 'Menunggu HP Baru', 'inactive' => 'Nonaktif',
        ];
        $rows = $directory->query($request->filters())->with(MobileAccountDirectory::relations())->lazy(200)
            ->map(function (Employee $employee) use ($directory, $statusLabels) {
                $row = $directory->row($employee);

                return [
                    $row['employee']['name'], $row['employee']['nik'], $row['employee']['registration_number'],
                    $row['account']['email'] ?? null, $row['account']['username'] ?? null, $row['employee']['position_title'],
                    $row['employee']['sub_unit']['name'] ?? null, $row['employee']['placement_object_name'], $row['employee']['employment_status'],
                    $row['device']['name'] ?? null,
                    $row['account'] === null ? 'Belum Punya Akun' : ($statusLabels[$row['account']['status']] ?? $row['account']['status']),
                ];
            });
        $today = LocalTime::today();

        return TableWorkbook::download(
            "Akun & Perangkat - {$today->format('Y-m-d')}.xlsx",
            'Akun & Perangkat',
            'Per tanggal '.$today->format('d-m-Y'),
            ['Karyawan', 'NIK', 'No. Registrasi', 'Email', 'Username', 'Jabatan', 'Subunit', 'Objek Penempatan', 'Status', 'Perangkat Terikat', 'Status Akun'],
            $rows,
        );
    }

    /**
     * Ringkasan Akun & Perangkat
     */
    public function summary(MobileAccountDirectory $directory): JsonResponse
    {
        return ApiResponse::success($directory->summary(), 'Ringkasan akun & perangkat.');
    }

    /**
     * Detail akun
     *
     * Baris daftar + perangkat lengkap, token, riwayat akun, rekap bulan ini, jumlah lokasi yang disimpan di HP.
     */
    public function show(User $user, MobileAccountDirectory $directory, MobileTokenService $tokens, EmployeeContext $context): JsonResponse
    {
        $employee = $this->employeeOf($user);
        $employee->load(MobileAccountDirectory::relations());
        $device = $user->boundDevice;
        $month = LocalTime::today()->startOfMonth();
        $monthEnd = $month->copy()->endOfMonth();

        $days = AttendanceDay::query()->where('employee_id', $employee->id)->whereDateBetween('date', $month->toDateString(), $monthEnd->toDateString());
        $events = fn () => AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereDateBetween('work_date', $month->toDateString(), $monthEnd->toDateString());
        $workGroupIds = $context->workGroups($employee)->pluck('id');

        return ApiResponse::success([
            ...$directory->row($employee),
            'device' => $device === null ? null : [
                'name' => $device->name,
                'platform' => $device->platform,
                'os_version' => $device->os_version,
                'app_version' => $device->app_version,
                'device_id' => $device->maskedDeviceId(),
                'bound_at' => $device->bound_at->toIso8601String(),
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            ],
            'tokens' => ['refresh_expires_at' => LocalTime::isoInstant($tokens->refreshExpiresAt($user))],
            'history' => $user->accountEvents()->latest('created_at')->limit(50)->get()->map(fn (UserAccountEvent $event) => [
                'event' => $event->event->value,
                'label' => $event->event->label(),
                'actor_name' => $event->actor_name,
                'device_name' => $event->device_name,
                'note' => $event->note,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->values(),
            'month_summary' => [
                'month' => $month->format('Y-m'),
                'present_days' => (clone $days)->where('status_code', AttendanceCode::Work->value)->count(),
                'late_minutes' => (int) (clone $days)->sum('late_minutes'),
                'outside_area_count' => $events()->where('employee_id', $employee->id)->whereNull('recorded_by')
                    ->where('attendance_mode', 'regular')->where('is_valid', false)->count(),
                'subordinate_events_recorded' => $events()->where('recorded_by', $user->id)->count(),
            ],
            'cached_locations_count' => AttendanceLocation::query()->active()
                ->whereHas('workGroups', fn ($query) => $query->whereKey($workGroupIds))
                ->count(),
        ], 'Detail akun.');
    }

    /**
     * Buat akun
     *
     * 422 bila karyawan nonaktif, sudah punya akun, tanpa pengenal login, atau pengenal bentrok dengan akun lain.
     */
    public function store(MobileAccountRequest $request, MobileAccountDirectory $directory): JsonResponse
    {
        $employee = Employee::query()->findOrFail($request->input('employee_id'));
        app(SubUnitAccess::class)->ensureEmployee($employee);
        $this->accounts->create($employee, $request->input('username'), (string) $request->input('password'));

        return ApiResponse::success($directory->row($employee->refresh()->load(MobileAccountDirectory::relations())), 'Akun berhasil dibuat.', 201);
    }

    /**
     * Buat akun massal
     *
     * Kata sandi acak per akun, hanya ditampilkan SEKALI di respons ini. Karyawan yang gagal ikut dilaporkan.
     */
    public function bulk(MobileAccountRequest $request): JsonResponse
    {
        $access = app(SubUnitAccess::class);
        $ids = array_values(array_filter((array) $request->input('employee_ids'), 'is_string'));
        if ($access->isLimited()) {
            foreach (Employee::query()->whereKey($ids)->get() as $employee) {
                $access->ensureEmployee($employee);
            }
        }

        $result = $this->accounts->bulkCreate($ids);

        return ApiResponse::success($result, count($result['created']).' akun berhasil dibuat.', 201);
    }

    /**
     * Ubah username
     */
    public function update(MobileAccountRequest $request, User $user, MobileAccountDirectory $directory): JsonResponse
    {
        $employee = $this->employeeOf($user);
        $this->accounts->updateUsername($user, $request->input('username'));

        return ApiResponse::success($directory->row($employee->refresh()->load(MobileAccountDirectory::relations())), 'Username berhasil diperbarui.');
    }

    /**
     * Reset kata sandi
     *
     * Ikatan HP otomatis dilepas dan semua token dicabut; karyawan login ulang dengan kata sandi baru.
     */
    public function resetPassword(MobileAccountRequest $request, User $user): JsonResponse
    {
        $this->ensureCanAssist($request, $user);
        $this->accounts->resetPassword($user, (string) $request->input('password'));

        return ApiResponse::success(null, 'Kata sandi berhasil direset. Ikatan HP dilepas.');
    }

    /**
     * Lepas ikatan HP
     *
     * Token dicabut. `pending_events` = absen tertunda terakhir yang dilaporkan HP itu (absen itu akan hilang bila HP
     * tidak login lagi dengan akun yang sama).
     */
    public function unbindDevice(MobileAccountRequest $request, User $user): JsonResponse
    {
        $this->ensureCanAssist($request, $user);
        $pending = $this->accounts->unbindDevice($user, $request->unbindReason());

        return ApiResponse::success(['pending_events' => $pending], 'Ikatan HP berhasil dilepas.');
    }

    /**
     * Cabut token
     *
     * Akun keluar dari HP; ikatan HP tetap.
     */
    public function revokeTokens(Request $request, User $user): JsonResponse
    {
        $this->ensureCanAssist($request, $user);
        $this->accounts->revokeTokens($user);

        return ApiResponse::success(null, 'Token berhasil dicabut.');
    }

    /** Karyawan pemilik akun; 404 untuk akun tanpa karyawan, 403 di luar cakupan sub unit. */
    private function employeeOf(User $user): Employee
    {
        $employee = $user->employee;
        abort_if($employee === null, 404, 'Akun ini tidak terhubung ke data karyawan.');
        app(SubUnitAccess::class)->ensureEmployee($employee);

        return $employee;
    }

    /** Akun berperan web hanya boleh dibantu pemilik akun.kelola (Admin SDM). */
    private function ensureCanAssist(Request $request, User $user): void
    {
        $this->employeeOf($user);
        if ($user->hasWebAccess() && ! $request->user()->hasAbility(Ability::AccountManage)) {
            SubUnitAccess::deny();
        }
    }
}
