<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * CAKUPAN DATA akun login per sub unit (RBAC).
 *
 *   - Admin SDM      : tidak dibatasi (subUnitId = null).
 *   - Admin Sub Unit : hanya data sub unitnya. Karyawan terlihat kalau punya penugasan (jabatan apa pun, termasuk
 *                      rangkap) di sub unit itu yang BERJALAN dalam rentang tanggal acuan:
 *                        tanpa periode      -> hari ini
 *                        ?period=YYYY-MM    -> sepanjang bulan itu s.d. tanggal acuannya (lihat DataPeriod::asOf)
 *                      Karyawan dengan jabatan aktif di dua sub unit terlihat oleh kedua admin.
 *
 * Satu instance per permintaan (didaftarkan di AppServiceProvider), jadi bisa diterima lewat constructor/method.
 * Ditolak = 403 "Anda tidak memiliki akses ke data ini." (bukan 404, supaya front end bisa menampilkan "Tidak punya akses").
 */
final class SubUnitAccess
{
    public const DENIED_MESSAGE = 'Anda tidak memiliki akses ke data ini.';

    /** Cakupan akun tanpa peran web: tidak cocok dengan sub unit mana pun. */
    private const NO_SUB_UNIT = '';

    private function __construct(public readonly ?string $subUnitId) {}

    public static function of(?User $user): self
    {
        if ($user !== null && $user->role === null) {
            // Akun tanpa peran (hanya aplikasi mobile) tidak pernah melihat data web: dibatasi ke sub unit yang tidak ada.
            return new self(self::NO_SUB_UNIT);
        }

        return new self($user?->role->needsSubUnit() ? $user->sub_unit_id : null);
    }

    /** Akun dibatasi ke satu sub unit? (false = Admin SDM / tanpa login) */
    public function isLimited(): bool
    {
        return $this->subUnitId !== null;
    }

    // ---------------------------------------------------------------------
    // Karyawan
    // ---------------------------------------------------------------------

    /**
     * Saring query karyawan ke yang terlihat (lihat aturan di atas). Admin SDM: query tidak diubah.
     *
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    public function scopeEmployees(Builder $query, ?string $period = null): Builder
    {
        return $this->scopeEmployeesBetween($query, ...self::window($period));
    }

    /**
     * Sama dengan scopeEmployees(), dengan rentang tanggal sendiri (mis. satu periode absensi).
     *
     * @param  Builder<Employee>  $query
     * @return Builder<Employee>
     */
    public function scopeEmployeesBetween(Builder $query, Carbon $from, Carbon $to): Builder
    {
        if (! $this->isLimited()) {
            return $query;
        }

        return $query->whereHas('assignments', fn (Builder $assignments) => $assignments
            ->where('sub_unit_id', $this->subUnitId)
            ->whereDate('start_date', '<=', $to->toDateString())
            ->where(fn (Builder $end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $from->toDateString())));
    }

    /** Karyawan ini terlihat (query ke database)? */
    public function canSeeEmployee(Employee $employee, ?string $period = null): bool
    {
        return ! $this->isLimited() || $this->scopeEmployees(Employee::query()->whereKey($employee->id), $period)->exists();
    }

    /**
     * Karyawan ini terlihat dalam rentang tanggal itu, memakai relasi assignments yang SUDAH dimuat
     * (untuk dashboard yang memuat semua karyawan sekali).
     */
    public function seesLoadedEmployee(Employee $employee, Carbon $from, Carbon $to): bool
    {
        if (! $this->isLimited()) {
            return true;
        }

        return $employee->assignments->contains(fn (PositionAssignment $assignment) => $assignment->sub_unit_id === $this->subUnitId
            && $assignment->start_date->lessThanOrEqualTo($to)
            && ($assignment->end_date === null || $assignment->end_date->greaterThanOrEqualTo($from)));
    }

    /**
     * DATA HISTORI (absensi, lembur): tanggal-tanggal dalam rentang itu ketika karyawan punya penugasan di sub unit
     * akun (relasi assignments harus sudah dimuat). null = tidak dibatasi (Admin SDM).
     * Contoh: dimutasi dari Gunung Mas ke Malabar 16 Oktober -> Admin Gunung Mas hanya 1–15 Oktober.
     *
     * @return list<string>|null tanggal YYYY-MM-DD, urut
     */
    public function datesOf(Employee $employee, Carbon $from, Carbon $to): ?array
    {
        if (! $this->isLimited()) {
            return null;
        }

        $dates = [];
        foreach ($employee->assignments as $assignment) {
            if ($assignment->sub_unit_id !== $this->subUnitId) {
                continue;
            }
            $start = $assignment->start_date->max($from);
            $end = $assignment->end_date === null ? $to->copy() : $assignment->end_date->min($to);
            for ($day = $start->copy(); $day->lessThanOrEqualTo($end); $day->addDay()) {
                $dates[$day->toDateString()] = true;
            }
        }
        ksort($dates);

        return array_keys($dates);
    }

    /** Data histori karyawan pada tanggal itu boleh diakses (query ke database)? */
    public function canAccessEmployeeOn(Employee|string $employee, Carbon|string $date): bool
    {
        if (! $this->isLimited()) {
            return true;
        }
        $day = Carbon::parse($date);

        return $this->scopeEmployeesBetween(Employee::query()->whereKey(is_string($employee) ? $employee : $employee->id), $day, $day)->exists();
    }

    /** 403 kalau data histori karyawan pada tanggal itu milik sub unit lain. */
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

    /**
     * Rentang tanggal acuan [awal, akhir]: tanpa periode = hari ini; dengan periode = tanggal 1 s.d. DataPeriod::asOf().
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private static function window(?string $period): array
    {
        if ($period === null || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $today = DataPeriod::asOfOrToday(null);

            return [$today, $today];
        }

        return [Carbon::parse($period.'-01'), DataPeriod::asOf($period)];
    }
}
