<?php

namespace App\Enums;

/**
 * KELOMPOK DAFTAR HADIR Konversi Finger Print (fingerprint_conversions.employee_category, ?employee_category=).
 * Sengaja terpisah dari EmployeeCategory supaya "all" tidak diterima endpoint Unggah Absensi / Lembur.
 *
 *   casual        Karyawan Casual
 *   daily_worker  Karyawan Daily Worker
 *   all           Semua karyawan = Casual + Daily Worker dalam satu konversi (Tetap & PKWT tidak ikut)
 */
enum FingerprintEmployeeGroup: string
{
    use HasValues;

    case Casual = 'casual';
    case DailyWorker = 'daily_worker';
    case All = 'all';

    public const INVALID_MESSAGE = 'Kelompok harus Casual, Daily Worker, atau Semua karyawan';

    public function label(): string
    {
        return match ($this) {
            self::Casual => 'Karyawan Casual',
            self::DailyWorker => 'Karyawan Daily Worker',
            self::All => 'Semua Karyawan',
        };
    }

    /**
     * Kategori karyawan yang dicakup.
     *
     * @return list<EmployeeCategory>
     */
    public function categories(): array
    {
        return match ($this) {
            self::Casual => [EmployeeCategory::Casual],
            self::DailyWorker => [EmployeeCategory::DailyWorker],
            self::All => [EmployeeCategory::Casual, EmployeeCategory::DailyWorker],
        };
    }

    /** Kategori tunggal untuk AttendanceEmployees::forPeriod(); null = Casual + Daily Worker. */
    public function category(): ?EmployeeCategory
    {
        return $this === self::All ? null : EmployeeCategory::from($this->value);
    }

    /** @return list<string> status kepegawaian yang termasuk kelompok ini */
    public function employmentStatusValues(): array
    {
        return array_merge(...array_map(fn (EmployeeCategory $category) => $category->employmentStatusValues(), $this->categories()));
    }

    /** Konversi kelompok ini menggantikan konversi kelompok $other (cakupannya mencakup)? */
    public function covers(self $other): bool
    {
        return $this === self::All || $this === $other;
    }

    /** @return list<self> kelompok yang digantikan konversi kelompok ini */
    public function covered(): array
    {
        return array_values(array_filter(self::cases(), fn (self $group) => $this->covers($group)));
    }
}
