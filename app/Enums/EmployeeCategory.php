<?php

namespace App\Enums;

use App\Models\Employee;

/**
 * KATEGORI KARYAWAN di Unggah Absensi & Lembur dan ekspor Daftar Upah (?employee_category=):
 *
 *   casual          Karyawan Casual              -> Daftar Hadir, Lembur Reguler, Lembur DW (kode DW = hari ke-21 dst)
 *   daily_worker    Karyawan Daily Worker        -> Daftar Hadir, Lembur Reguler (tanpa kode DW & Lembur DW)
 *   permanent_pkwt  Karyawan Tetap + PKWT        -> HANYA Lembur Reguler (biaya lembur null sampai skema upahnya ada)
 *
 * Kategori = employment_status karyawan SAAT INI.
 * Istilah: "Daily Worker" = kategori ini; "DW" = kode hari / Lembur DW (milik Casual).
 */
enum EmployeeCategory: string
{
    use HasValues;

    case Casual = 'casual';
    case DailyWorker = 'daily_worker';
    case PermanentPkwt = 'permanent_pkwt';

    public const INVALID_MESSAGE = 'Kategori karyawan harus Casual, Daily Worker, atau Tetap & PKWT';

    /** Untuk endpoint yang hanya mengenal karyawan berupah harian (rekap daftar hadir, ekspor Daftar Upah). */
    public const DAILY_WAGE_INVALID_MESSAGE = 'Kategori karyawan harus Casual atau Daily Worker';

    public const DW_ONLY_CASUAL_MESSAGE = 'Lembur DW hanya untuk karyawan Casual';

    public const DW_CODE_ONLY_CASUAL_MESSAGE = 'Kode DW hanya untuk karyawan Casual';

    public const REGULAR_OVERTIME_ONLY_MESSAGE = 'Karyawan Tetap & PKWT hanya untuk Lembur Reguler';

    /** @return list<EmploymentStatus> status karyawan yang termasuk kategori ini */
    public function employmentStatuses(): array
    {
        return match ($this) {
            self::Casual => [EmploymentStatus::Casual],
            self::DailyWorker => [EmploymentStatus::DailyWorker],
            self::PermanentPkwt => [EmploymentStatus::Permanent, EmploymentStatus::Contract],
        };
    }

    /** @return list<string> nilai employment_status kategori ini */
    public function employmentStatusValues(): array
    {
        return array_map(fn (EmploymentStatus $status) => $status->value, $this->employmentStatuses());
    }

    /** "Karyawan Casual" / "Karyawan Daily Worker" / "Karyawan Tetap & PKWT". */
    public function label(): string
    {
        return $this === self::PermanentPkwt ? 'Karyawan Tetap & PKWT' : $this->employmentStatuses()[0]->value;
    }

    /** "Casual" / "Daily Worker" / "Tetap & PKWT". */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Casual => 'Casual',
            self::DailyWorker => 'Daily Worker',
            self::PermanentPkwt => 'Tetap & PKWT',
        };
    }

    /** Karyawan berupah harian (punya Daftar Hadir & Daftar Upah)? */
    public function isDailyWage(): bool
    {
        return $this !== self::PermanentPkwt;
    }

    /** Lembur DW & kode DW hanya untuk Casual. */
    public function allowsDw(): bool
    {
        return $this === self::Casual;
    }

    /** @return list<AttendanceImportType> jenis unggahan (tab) kategori ini, urut tampil */
    public function importTypes(): array
    {
        return match ($this) {
            self::Casual => [AttendanceImportType::AttendanceList, AttendanceImportType::RegularOvertime, AttendanceImportType::DailyWorkerOvertime],
            self::DailyWorker => [AttendanceImportType::AttendanceList, AttendanceImportType::RegularOvertime],
            self::PermanentPkwt => [AttendanceImportType::RegularOvertime],
        };
    }

    /** Pesan 422 kalau jenis unggahan tidak tersedia untuk kategori ini; null = tersedia. */
    public function importTypeError(AttendanceImportType $type): ?string
    {
        if (in_array($type, $this->importTypes(), true)) {
            return null;
        }

        return $type === AttendanceImportType::DailyWorkerOvertime ? self::DW_ONLY_CASUAL_MESSAGE : self::REGULAR_OVERTIME_ONLY_MESSAGE;
    }

    /** Kategori dari employment_status; null = status tidak dikenal. */
    public static function fromEmploymentStatus(?string $employmentStatus): ?self
    {
        return match ($employmentStatus) {
            EmploymentStatus::Casual->value => self::Casual,
            EmploymentStatus::DailyWorker->value => self::DailyWorker,
            EmploymentStatus::Permanent->value, EmploymentStatus::Contract->value => self::PermanentPkwt,
            default => null,
        };
    }

    public static function of(Employee $employee): ?self
    {
        return self::fromEmploymentStatus($employee->employment_status);
    }

    /** @return list<string> nilai kategori berupah harian (casual, daily_worker) */
    public static function dailyWageValues(): array
    {
        return [self::Casual->value, self::DailyWorker->value];
    }

    /** Pesan baris unggahan berisi karyawan kategori lain, mis. "Karyawan Daily Worker — unggah di tab Karyawan Daily Worker". */
    public function wrongTabMessage(): string
    {
        return "{$this->label()} — unggah di tab {$this->label()}";
    }
}
