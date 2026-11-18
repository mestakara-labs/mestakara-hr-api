<?php

namespace App\Services\Mobile;

use App\Enums\AccountEventType;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\EmployeeActiveStatus;
use App\Enums\MobileAccountStatus;
use App\Models\Employee;
use App\Models\User;
use App\Models\UserAccountEvent;
use App\Models\UserDevice;
use App\Services\Audit\AuditLogger;
use App\Support\LoginIdentifiers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * AKUN & PERANGKAT karyawan (web admin, Bagian A):
 *
 *   create()          buat akun mobile (tanpa peran) untuk satu karyawan; pengenal disalin dari data karyawan
 *   bulkCreate()      buat akun massal dengan kata sandi acak per akun (dikembalikan SEKALI)
 *   updateUsername()  ubah / hapus username
 *   resetPassword()   reset kata sandi → otomatis melepas ikatan HP & mencabut semua token (AUTH-09)
 *   unbindDevice()    lepas ikatan HP → token dicabut; karyawan login ulang dari HP baru
 *   revokeTokens()    cabut semua token mobile (keluar dari HP), ikatan HP tetap
 *
 * Semua dicatat di riwayat akun (user_account_events) dan log audit (entitas akun-mobile / akun).
 */
class MobileAccountService
{
    public function __construct(private MobileTokenService $tokens) {}

    /** Status akun untuk tampilan web. Butuh relasi boundDevice (opsional, dimuat bila belum). */
    public static function statusOf(User $user): MobileAccountStatus
    {
        return match (true) {
            ! $user->is_active => MobileAccountStatus::Inactive,
            $user->boundDevice !== null => MobileAccountStatus::Active,
            $user->lastUnboundDevice !== null => MobileAccountStatus::AwaitingDevice,
            default => MobileAccountStatus::NeverLoggedIn,
        };
    }

    /**
     * Buat akun untuk karyawan. 422: karyawan nonaktif, sudah punya akun, tanpa pengenal login, atau pengenal bentrok.
     */
    public function create(Employee $employee, ?string $username, string $password): User
    {
        $errors = $this->creationErrors($employee, $username);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($employee, $username, $password) {
            $user = User::query()->create([
                'employee_id' => $employee->id,
                'name' => $employee->name,
                'email' => $employee->email,
                'nik' => $employee->nik,
                'registration_number' => $employee->registration_number,
                'username' => $username,
                'password' => $password,
                'role' => null,
                'is_active' => true,
            ]);
            UserAccountEvent::record($user, AccountEventType::Created);

            return $user;
        });
    }

    /**
     * Buat akun massal. Kata sandi acak per akun; tampil sekali di respons (untuk dicetak / diunduh).
     *
     * @param  list<string>  $employeeIds
     * @return array{created: list<array{employee_id: string, user_id: string, name: string, login_hint: ?string, password: string}>, failed: list<array{employee_id: string, name: ?string, reason: string}>}
     */
    public function bulkCreate(array $employeeIds): array
    {
        $employees = Employee::query()->whereKey($employeeIds)->get()->keyBy('id');
        $created = [];
        $failed = [];

        foreach (array_values(array_unique($employeeIds)) as $employeeId) {
            $employee = $employees->get($employeeId);
            if ($employee === null) {
                $failed[] = ['employee_id' => $employeeId, 'name' => null, 'reason' => 'Karyawan tidak ditemukan'];

                continue;
            }

            $errors = $this->creationErrors($employee, null);
            if ($errors !== []) {
                $failed[] = ['employee_id' => $employee->id, 'name' => $employee->name, 'reason' => (string) reset($errors)];

                continue;
            }

            $password = self::randomPassword();
            $user = $this->create($employee, null, $password);
            $created[] = [
                'employee_id' => $employee->id,
                'user_id' => $user->id,
                'name' => $employee->name,
                'login_hint' => LoginIdentifiers::hint($user),
                'password' => $password,
            ];
        }

        return ['created' => $created, 'failed' => $failed];
    }

    /** Ubah username (null = hapus). 422 bila bentrok atau akun jadi tanpa pengenal. */
    public function updateUsername(User $user, ?string $username): User
    {
        $username = $username === null || trim($username) === '' ? null : mb_strtolower(trim($username));
        if ($username === $user->username) {
            return $user;
        }

        $errors = LoginIdentifiers::conflicts(['username' => $username], $user->id);
        if ($errors === [] && ! LoginIdentifiers::hasAny([...$user->only(LoginIdentifiers::FIELDS), 'username' => $username])) {
            $errors['username'] = 'Akun harus punya minimal satu pengenal login (email, NIK, No. Registrasi, atau username)';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($user, $username) {
            $old = $user->username;
            $user->update(['username' => $username]);
            UserAccountEvent::record($user, AccountEventType::UsernameChanged, note: ($old ?? '-').' → '.($username ?? '-'));

            return $user;
        });
    }

    /** Reset kata sandi: ikatan HP dilepas dan semua token mobile dicabut (karyawan login ulang). */
    public function resetPassword(User $user, string $password): User
    {
        return DB::transaction(function () use ($user, $password) {
            $user->update(['password' => $password]);
            $this->releaseDevice($user, 'Reset kata sandi');
            $this->tokens->revokeMobile($user);
            UserAccountEvent::record($user, AccountEventType::PasswordReset);
            $this->audit($user, [AuditLogger::change('kata_sandi', null, 'direset')]);

            return $user;
        });
    }

    /**
     * Lepas ikatan HP & cabut token. Hasilnya absen tertunda terakhir yang dilaporkan HP itu (untuk peringatan web).
     *
     * @return array{count: int, reported_at: ?string}|null
     */
    public function unbindDevice(User $user, string $reason): ?array
    {
        return DB::transaction(function () use ($user, $reason) {
            $device = $this->releaseDevice($user, $reason);
            if ($device === null) {
                throw ValidationException::withMessages(['device' => 'Akun ini tidak sedang terikat ke HP']);
            }
            $this->tokens->revokeMobile($user);

            return $device->pending_events_count === null ? null : [
                'count' => $device->pending_events_count,
                'reported_at' => $device->pending_reported_at?->toIso8601String(),
            ];
        });
    }

    /** Cabut semua token mobile (keluar dari HP). Ikatan HP tetap, jadi login ulang dari HP yang sama. */
    public function revokeTokens(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->tokens->revokeMobile($user);
            UserAccountEvent::record($user, AccountEventType::TokensRevoked, $user->boundDevice?->name);
            $this->audit($user, [AuditLogger::change('token', null, 'dicabut')]);
        });
    }

    /** Kata sandi acak yang mudah dibaca: 4 huruf + 4 angka, mis. "kpmt4821". */
    public static function randomPassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyz';
        $word = '';
        for ($i = 0; $i < 4; $i++) {
            $word .= $letters[random_int(0, strlen($letters) - 1)];
        }

        return $word.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Alasan akun TIDAK bisa dibuat untuk karyawan ini: [isian => pesan].
     *
     * @return array<string, string>
     */
    public function creationErrors(Employee $employee, ?string $username): array
    {
        if ($employee->active_status === EmployeeActiveStatus::Inactive->value) {
            return ['employee_id' => 'Karyawan sudah nonaktif'];
        }
        if (User::query()->where('employee_id', $employee->id)->exists()) {
            return ['employee_id' => 'Karyawan ini sudah punya akun'];
        }

        $identifiers = [
            'email' => $employee->email,
            'nik' => $employee->nik,
            'registration_number' => $employee->registration_number,
            'username' => $username,
        ];
        if (! LoginIdentifiers::hasAny($identifiers)) {
            return ['username' => 'Karyawan tidak punya email, NIK, maupun No. Registrasi; isi username sebagai pengenal login'];
        }

        $conflicts = LoginIdentifiers::conflicts($identifiers);
        if (isset($conflicts['username'])) {
            return ['username' => $conflicts['username']];
        }

        return $conflicts === [] ? [] : ['employee_id' => (string) reset($conflicts)];
    }

    /** Lepas perangkat aktif (kalau ada) dan catat di riwayat akun. */
    private function releaseDevice(User $user, string $reason): ?UserDevice
    {
        $device = UserDevice::query()->where('user_id', $user->id)->whereNull('unbound_at')->lockForUpdate()->first();
        if ($device === null) {
            return null;
        }

        $device->update(['unbound_at' => now(), 'unbound_reason' => Str::limit($reason, 250), 'unbound_by' => auth()->id()]);
        UserAccountEvent::record($user, AccountEventType::DeviceUnbound, $device->name, $reason);
        $this->audit($user, [AuditLogger::change('perangkat', $device->name ?? $device->maskedDeviceId(), null), AuditLogger::change('alasan', null, $reason)]);

        return $device;
    }

    /** @param  list<array{field: string, old_value: ?string, new_value: ?string}>  $changes */
    private function audit(User $user, array $changes): void
    {
        AuditLogger::record(AuditAction::Updated, AuditEntity::ofModel($user), $user->id, $user->name, $changes);
    }
}
