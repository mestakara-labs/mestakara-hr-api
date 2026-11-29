<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * CAKUPAN DATA akun login (RBAC).
 *
 *   - Superadmin     : tidak dibatasi (subUnitId = null).
 *   - Admin Sub Unit : DATA KARYAWAN hanya untuk KARYAWAN YANG DIKELOLA akun itu (admin_account_managed_employees,
 *                      diisi Superadmin di menu Manajemen Role), di SEMUA tanggal (tanpa cek penugasan per tanggal).
 *                      Karyawan dikelola boleh berada di sub unit lain; karyawan dimutasi tetap di daftar.
 *                      Data yang tidak menyangkut karyawan tertentu (regu, jadwal, lokasi absen) tetap per sub unit
 *                      akun (subUnitId, lihat allowsSubUnit()).
 *
 * Instance dibuat ulang tiap kali diminta dari container (bind), daftar karyawan dikelola dibaca sekali per instance.
 * Ditolak = 403 "Anda tidak memiliki akses ke data ini." (bukan 404, supaya front end bisa menampilkan "Tidak punya akses").
 */
final class SubUnitAccess
{
    public const DENIED_MESSAGE = 'Anda tidak memiliki akses ke data ini.';

    /** Cakupan akun tanpa peran web: tidak cocok dengan sub unit mana pun. */
    private const NO_SUB_UNIT = '';

    /** @var array<string, true>|null id karyawan dikelola (dibaca saat pertama dibutuhkan) */
    private ?array $managedIds = null;

    private function __construct(public readonly ?string $subUnitId, private readonly ?string $accountId = null) {}

    public static function of(?User $user): self
    {
        if ($user !== null && $user->role === null) {
            // Akun tanpa peran (hanya aplikasi mobile) tidak pernah melihat data web: tanpa sub unit & tanpa karyawan.
            return new self(self::NO_SUB_UNIT);
        }

        return $user?->role->needsSubUnit() ? new self($user->sub_unit_id, $user->id) : new self(null);
    }

    /** Akun dibatasi (Admin Sub Unit)? (false = Superadmin / tanpa login) */
    public function isLimited(): bool
    {
        return $this->subUnitId !== null;
    }

    /**
     * Kunci cakupan untuk cache hasil hitungan: "all" (tidak dibatasi) atau sidik daftar karyawan dikelola, jadi cache
     * otomatis berbeda saat daftarnya berubah.
     */
    public function cacheScope(): string
    {
        if (! $this->isLimited()) {
            return 'all';
        }

        $ids = array_keys($this->managedIds());
        sort($ids);

        return 'm'.md5(implode(',', $ids));
    }

    // ---------------------------------------------------------------------
    // Karyawan
    // ---------------------------------------------------------------------

    /**
     * Saring query karyawan ke yang terlihat (karyawan dikelola). Superadmin: query tidak diubah.
     * $period tidak lagi membatasi (karyawan dikelola terlihat di semua tanggal); dipertahankan untuk pemanggil lama.
     *
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    public function scopeEmployees(Builder $query, ?string $period = null): Builder
    {
        if (! $this->isLimited()) {
            return $query;
        }

        return $this->scopeEmployeeColumn($query, $query->qualifyColumn('id'));
    }

    /**
     * Sama dengan scopeEmployees() (rentang tanggal tidak membatasi lagi; dipertahankan untuk pemanggil lama).
     *
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    public function scopeEmployeesBetween(Builder $query, Carbon $from, Carbon $to): Builder
    {
        return $this->scopeEmployees($query);
    }

    /**
     * Saring query apa pun (Eloquent / query builder) lewat kolom id karyawannya, mis. 'attendance_events.employee_id'.
     * Superadmin: query tidak diubah.
     *
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public function scopeEmployeeColumn(EloquentBuilder|QueryBuilder $query, string $column): EloquentBuilder|QueryBuilder
    {
        if (! $this->isLimited()) {
            return $query;
        }

        return $query->whereIn($column, DB::table('admin_account_managed_employees')
            ->select('employee_id')
            ->where('user_id', $this->accountId ?? ''));
    }

    /** Karyawan ini terlihat (karyawan dikelola)? */
    public function canSeeEmployee(Employee $employee, ?string $period = null): bool
    {
        return $this->managesEmployee($employee->id);
    }

    /** Karyawan ini terlihat? Tanpa query per karyawan (dipakai dashboard yang memuat semua karyawan sekali). */
    public function seesLoadedEmployee(Employee $employee, Carbon $from, Carbon $to): bool
    {
        return $this->managesEmployee($employee->id);
    }

    /**
     * DATA HISTORI (absensi, lembur): tanggal-tanggal dalam rentang itu yang boleh diakses. Karyawan dikelola = semua
     * tanggal; karyawan lain = tidak ada. null = tidak dibatasi (Superadmin).
     *
     * @return list<string>|null tanggal YYYY-MM-DD, urut
     */
    public function datesOf(Employee $employee, Carbon $from, Carbon $to): ?array
    {
        if (! $this->isLimited()) {
            return null;
        }
        if (! $this->managesEmployee($employee->id)) {
            return [];
        }

        $dates = [];
        for ($day = $from->copy()->startOfDay(); $day->lessThanOrEqualTo($to); $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /** Data histori karyawan pada tanggal itu boleh diakses? (karyawan dikelola = semua tanggal) */
    public function canAccessEmployeeOn(Employee|string $employee, Carbon|string $date): bool
    {
        return $this->managesEmployee(is_string($employee) ? $employee : $employee->id);
    }

    /** 403 kalau data histori karyawan itu di luar cakupan. */
    public function ensureEmployeeOn(Employee|string $employee, Carbon|string $date): void
    {
        if (! $this->canAccessEmployeeOn($employee, $date)) {
            self::deny();
        }
    }

    /** 403 kalau karyawan di luar cakupan. */
    public function ensureEmployee(Employee $employee, ?string $period = null): void
    {
        if (! $this->canSeeEmployee($employee, $period)) {
            self::deny();
        }
    }

    /** Karyawan ini dikelola akun (selalu true untuk Superadmin)? */
    public function managesEmployee(string $employeeId): bool
    {
        return ! $this->isLimited() || isset($this->managedIds()[$employeeId]);
    }

    /**
     * Id karyawan dikelola; null = tidak dibatasi (Superadmin).
     *
     * @return list<string>|null
     */
    public function managedEmployeeIds(): ?array
    {
        return $this->isLimited() ? array_keys($this->managedIds()) : null;
    }

    /** @return array<string, true> */
    private function managedIds(): array
    {
        return $this->managedIds ??= $this->accountId === null ? [] : array_fill_keys(
            DB::table('admin_account_managed_employees')->where('user_id', $this->accountId)->pluck('employee_id')->all(),
            true,
        );
    }

    // ---------------------------------------------------------------------
    // Sub unit
    // ---------------------------------------------------------------------

    /** Sub unit ini milik akun (selalu true untuk Admin SDM)? */
    public function allowsSubUnit(?string $subUnitId): bool
    {
        return ! $this->isLimited() || $subUnitId === $this->subUnitId;
    }

    /** 403 kalau data milik sub unit lain. */
    public function ensureSubUnit(?string $subUnitId): void
    {
        if (! $this->allowsSubUnit($subUnitId)) {
            self::deny();
        }
    }

    /**
     * 403 kalau filter sub unit yang dikirim menunjuk sub unit lain.
     *
     * @param  list<string>  $subUnitIds
     */
    public function ensureSubUnits(array $subUnitIds): void
    {
        foreach ($subUnitIds as $subUnitId) {
            $this->ensureSubUnit($subUnitId);
        }
    }

    public static function deny(): never
    {
        abort(403, self::DENIED_MESSAGE);
    }
}
