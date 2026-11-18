<?php

namespace App\Models;

use App\Enums\Ability;
use App\Enums\UserRole;
use App\Models\Concerns\Auditable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Akun login dashboard (tabel users).
 *
 * Login memakai NIK atau email + kata sandi; token dibuat oleh Laravel Sanctum.
 * Hak akses ditentukan peran (role) lewat matriks UserRole::abilities(); Admin Sub Unit terikat ke satu sub unit.
 */
#[Fillable(['employee_id', 'nik', 'name', 'email', 'password', 'role', 'sub_unit_id', 'is_active', 'deactivated_at', 'last_login_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasApiTokens, HasFactory, HasUuids, Notifiable;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'deactivated_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** Waktu login terakhir tidak dicatat di log audit (login dicatat sebagai entri "login" tersendiri). */
    public function auditExcluded(): array
    {
        return ['last_login_at'];
    }

    /** Karyawan pemilik akun (kosong untuk akun awal dari seeder). */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Sub unit akun Admin Sub Unit (null untuk Admin SDM). */
    public function subUnit(): BelongsTo
    {
        return $this->belongsTo(SubUnit::class);
    }

    /** Akun ini punya kemampuan tersebut (menurut matriks peran)? */
    public function hasAbility(Ability $ability): bool
    {
        return in_array($ability, $this->role->abilities(), true);
    }

    /**
     * Nilai semua ability akun ini, mis. ["dashboard.lihat", "karyawan.lihat"]. Dikirim ke front end.
     *
     * @return list<string>
     */
    public function abilityValues(): array
    {
        return array_map(fn (Ability $ability) => $ability->value, $this->role->abilities());
    }

    /** Akun Admin SDM yang masih aktif? (dipakai pengaman "Admin SDM aktif terakhir") */
    public function isActiveAdminSdm(): bool
    {
        return $this->is_active && $this->role === UserRole::AdminSdm;
    }

    /**
     * Cari akun dari isian "NIK atau Email" di halaman login.
     * Email dibandingkan tanpa membedakan huruf besar/kecil.
     */
    public static function findByLogin(string $login): ?self
    {
        return self::query()
            ->where('nik', $login)
            ->orWhereRaw('LOWER(email) = ?', [mb_strtolower($login)])
            ->first();
    }
}
