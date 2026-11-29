<?php

namespace App\Models;

use App\Enums\Ability;
use App\Enums\UserRole;
use App\Models\Concerns\Auditable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Akun login (tabel users). SATU akun per karyawan, dipakai web dan aplikasi mobile.
 *
 * Pengenal login: email / NIK / No. Registrasi / username (lihat findByLogin(), keunikan di App\Support\LoginIdentifiers).
 * Email, NIK, No. Registrasi disalin dari data karyawan dan ikut berubah (App\Observers\EmployeeAccountObserver).
 * Hak akses WEB ditentukan peran (role) lewat matriks UserRole::abilities(); Admin Sub Unit terikat ke satu sub unit.
 * Akun TANPA peran = hanya aplikasi mobile (login web ditolak 403). Kemampuan mobile dihitung dari data karyawan
 * (App\Services\Mobile\MobileCapabilities), tidak disimpan.
 */
#[Fillable([
    'employee_id', 'nik', 'username', 'registration_number', 'name', 'email', 'password', 'role', 'sub_unit_id',
    'is_active', 'deactivated_at', 'last_login_at',
])]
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

    /**
     * Karyawan yang dikelola akun Admin Sub Unit (cakupan datanya). Superadmin tidak punya daftar (mengelola semua).
     * Diisi lewat App\Services\Account\ManagedEmployeeService, tidak dicatat otomatis oleh Auditable.
     */
    public function managedEmployees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'admin_account_managed_employees')->withTimestamps();
    }

    /** Riwayat perangkat (HP) akun ini. */
    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    /** Perangkat yang sedang terikat (paling banyak satu). */
    public function boundDevice(): HasOne
    {
        return $this->hasOne(UserDevice::class)->whereNull('unbound_at')->latestOfMany('bound_at');
    }

    /** Perangkat terakhir yang ikatannya dilepas. */
    public function lastUnboundDevice(): HasOne
    {
        return $this->hasOne(UserDevice::class)->whereNotNull('unbound_at')->latestOfMany('unbound_at');
    }

    public function accountEvents(): HasMany
    {
        return $this->hasMany(UserAccountEvent::class);
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(MobileRefreshToken::class);
    }

    /** Akun punya akses web (punya peran)? Akun tanpa peran hanya untuk aplikasi mobile. */
    public function hasWebAccess(): bool
    {
        return $this->role !== null;
    }

    /** @param  Builder<User>  $query */
    public function scopeWithWebAccess(Builder $query): void
    {
        $query->whereNotNull('role');
    }

    /** Akun ini punya kemampuan tersebut (menurut matriks peran)? Akun tanpa peran tidak punya ability web apa pun. */
    public function hasAbility(Ability $ability): bool
    {
        return $this->role !== null && in_array($ability, $this->role->abilities(), true);
    }

    /**
     * Nilai semua ability akun ini, mis. ["dashboard.lihat", "karyawan.lihat"]. Dikirim ke front end.
     *
     * @return list<string>
     */
    public function abilityValues(): array
    {
        return array_map(fn (Ability $ability) => $ability->value, $this->role?->abilities() ?? []);
    }

    /** Akun Admin SDM yang masih aktif? (dipakai pengaman "Admin SDM aktif terakhir") */
    public function isActiveAdminSdm(): bool
    {
        return $this->is_active && $this->role === UserRole::Superadmin;
    }

    /**
     * Cari akun dari isian pengenal login: email, NIK, No. Registrasi, atau username (web & mobile).
     * Semua dibandingkan tanpa membedakan huruf besar/kecil. Pengenal unik di antara semua akun (LoginIdentifiers).
     */
    public static function findByLogin(string $login): ?self
    {
        $value = mb_strtolower(trim($login));
        if ($value === '') {
            return null;
        }

        return self::query()
            ->where(fn (Builder $query) => $query
                ->whereRaw('LOWER(email) = ?', [$value])
                ->orWhereRaw('LOWER(nik) = ?', [$value])
                ->orWhereRaw('LOWER(registration_number) = ?', [$value])
                ->orWhere('username', $value))
            ->first();
    }

    /** Username selalu disimpan huruf kecil (unik tanpa membedakan huruf besar/kecil). */
    public function setUsernameAttribute(?string $value): void
    {
        $this->attributes['username'] = $value === null || trim($value) === '' ? null : mb_strtolower(trim($value));
    }
}
