<?php

namespace App\Services\Account;

use App\Enums\AccountEventType;
use App\Enums\EmployeeActiveStatus;
use App\Enums\UserRole;
use App\Jobs\SendMobilePush;
use App\Models\User;
use App\Models\UserAccountEvent;
use App\Services\Mobile\MobileTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manajemen akun role (menu Manajemen Role, hanya Superadmin): beri peran ke akun mobile karyawan, ubah peran,
 * aktif/nonaktif, cabut peran.
 *
 * Pengaman: aplikasi harus selalu punya minimal SATU Admin SDM aktif. Admin SDM aktif terakhir tidak boleh
 * dinonaktifkan, diturunkan perannya, atau dihapus. Akun yang sedang dipakai juga tidak boleh menonaktifkan/menghapus dirinya.
 */
class UserAccountService
{
    public function __construct(private MobileTokenService $tokens, private ManagedEmployeeService $managedEmployees) {}

    /**
     * Tambah akun role: akun mobile karyawan diberi peran (tidak ada akun / kata sandi baru).
     * Admin Sub Unit langsung diberi daftar karyawan dikelola (minimal satu).
     *
     * @param  array{role: UserRole, sub_unit_id: ?string}  $roleData  hasil UserRequest::roleData()
     * @param  list<string>  $managedEmployeeIds
     */
    public function create(User $mobileAccount, array $roleData, array $managedEmployeeIds): User
    {
        return DB::transaction(function () use ($mobileAccount, $roleData, $managedEmployeeIds) {
            $mobileAccount->update($roleData);

            if (ManagedEmployeeService::hasList($mobileAccount)) {
                $this->managedEmployees->replace($mobileAccount, $managedEmployeeIds, errorField: 'managed_employee_ids');
            }

            return $mobileAccount;
        });
    }

    /**
     * Ubah peran / sub unit. Ganti sub unit tidak mengubah daftar karyawan dikelola.
     * Admin Sub Unit -> Superadmin: daftar dihapus. Superadmin -> Admin Sub Unit: daftar diisi semua karyawan aktif
     * di sub unit barunya.
     *
     * @param  array{role: UserRole, sub_unit_id: ?string}  $roleData  hasil UserRequest::roleData()
     */
    public function update(User $user, array $roleData): User
    {
        return DB::transaction(function () use ($user, $roleData) {
            if ($roleData['role'] !== UserRole::Superadmin) {
                $this->ensureAnotherActiveAdminSdm($user, 'role', 'Superadmin aktif terakhir tidak boleh diturunkan perannya');
            }

            $hadList = ManagedEmployeeService::hasList($user);
            $user->update($roleData);

            if ($hadList && ! ManagedEmployeeService::hasList($user)) {
                $this->managedEmployees->clear($user);
            } elseif (! $hadList && ManagedEmployeeService::hasList($user)) {
                $user->managedEmployees()->sync($this->managedEmployees->defaultIdsFor($user->sub_unit_id));
            }

            return $user;
        });
    }

    /** Aktifkan akun. Ditolak kalau karyawan pemiliknya sudah nonaktif. */
    public function activate(User $user): User
    {
        if ($user->employee?->active_status === EmployeeActiveStatus::Inactive->value) {
            throw ValidationException::withMessages(['is_active' => 'Karyawan pemilik akun sudah nonaktif, jadi akunnya tidak bisa diaktifkan']);
        }

        $user->update(['is_active' => true, 'deactivated_at' => null]);
        UserAccountEvent::record($user, AccountEventType::Activated);

        return $user;
    }

    /** Nonaktifkan akun dan cabut semua tokennya (langsung keluar di semua perangkat). */
    public function deactivate(User $user, User $actor): User
    {
        return DB::transaction(function () use ($user, $actor) {
            $this->ensureNotSelf($user, $actor, 'is_active', 'Anda tidak dapat menonaktifkan akun Anda sendiri');
            $this->ensureAnotherActiveAdminSdm($user, 'is_active', 'Superadmin aktif terakhir tidak boleh dinonaktifkan');

            $user->update(['is_active' => false, 'deactivated_at' => now()]);
            $this->tokens->revokeAll($user);
            UserAccountEvent::record($user, AccountEventType::Deactivated, actor: $actor);

            return $user;
        });
    }

    /**
     * Hapus akun role = CABUT PERAN: peran, sub unit, dan daftar karyawan dikelola dikosongkan; token web dicabut.
     * Akun mobile karyawan tetap berjalan. Akun tanpa karyawan (akun awal dari seeder) dihapus beserta tokennya.
     */
    public function delete(User $user, User $actor): void
    {
        DB::transaction(function () use ($user, $actor) {
            $this->ensureNotSelf($user, $actor, 'user', 'Anda tidak dapat menghapus akun Anda sendiri');
            $this->ensureAnotherActiveAdminSdm($user, 'user', 'Superadmin aktif terakhir tidak boleh dihapus');

            if ($user->employee_id === null) {
                $user->tokens()->delete();
                $user->delete();

                return;
            }

            $this->managedEmployees->clear($user);
            $user->update(['role' => null, 'sub_unit_id' => null]);
            $this->tokens->revokeWeb($user);
            // Aplikasi memuat ulang /mobile/me dan menyembunyikan panel admin.
            dispatch(SendMobilePush::dataOnly($user, 'role_revoked'))->afterCommit();
        });
    }

    /** Tolak (422) kalau $user adalah Admin SDM aktif dan tidak ada Admin SDM aktif lain. */
    private function ensureAnotherActiveAdminSdm(User $user, string $field, string $message): void
    {
        if (! $user->isActiveAdminSdm()) {
            return;
        }

        $hasAnother = User::query()
            ->where('role', UserRole::Superadmin)
            ->where('is_active', true)
            ->whereKeyNot($user->id)
            ->lockForUpdate()
            ->exists();

        if (! $hasAnother) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    private function ensureNotSelf(User $user, User $actor, string $field, string $message): void
    {
        if ($user->is($actor)) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
