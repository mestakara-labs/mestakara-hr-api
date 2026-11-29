<?php

namespace App\Services\Payroll;

use App\Enums\EmployeeCategory;
use App\Enums\PayrollDocument;

/**
 * STATUS KARYAWAN YANG DIEKSPOR di Daftar Upah / Payroll / SPKL (employment_statuses[]): satu atau beberapa kategori
 * berupah harian (sementara hanya Karyawan Casual & Karyawan Daily Worker; Tetap & PKWT ditunda).
 * Dokumen yang memuat Lembur DW (spkl_all, spkl_dw) hanya berisi karyawan Casual (lihat forDocument()).
 */
final class EmploymentSelection
{
    /** @param  list<EmployeeCategory>  $categories  urut Casual, Daily Worker; tidak kosong */
    private function __construct(public readonly array $categories) {}

    /** @param  list<EmployeeCategory>  $categories */
    public static function of(array $categories): self
    {
        $ordered = array_values(array_filter(EmployeeCategory::cases(), fn (EmployeeCategory $category) => in_array($category, $categories, true)));

        return new self($ordered);
    }

    /**
     * Dari nilai employment_status, mis. ["Karyawan Casual", "Karyawan Daily Worker"].
     *
     * @param  list<string>  $employmentStatuses
     */
    public static function fromEmploymentStatuses(array $employmentStatuses): self
    {
        return self::of(array_values(array_filter(array_map(EmployeeCategory::fromEmploymentStatus(...), $employmentStatuses))));
    }

    /** Pilihan untuk dokumen itu: dokumen Lembur DW hanya Casual (bisa jadi kosong). */
    public function forDocument(PayrollDocument $document): self
    {
        return $document->usesDw()
            ? new self(array_values(array_filter($this->categories, fn (EmployeeCategory $category) => $category->allowsDw())))
            : $this;
    }

    public function isEmpty(): bool
    {
        return $this->categories === [];
    }

    /** @return list<string> nilai employment_status yang diekspor */
    public function employmentStatusValues(): array
    {
        $values = [];
        foreach ($this->categories as $category) {
            array_push($values, ...$category->employmentStatusValues());
        }

        return $values;
    }

    /** "Karyawan Casual" / "Karyawan Casual & Daily Worker" (untuk nama file). */
    public function label(): string
    {
        return 'Karyawan '.$this->shortLabel();
    }

    /** "Casual" / "Casual & Daily Worker". */
    public function shortLabel(): string
    {
        return implode(' & ', array_map(fn (EmployeeCategory $category) => $category->shortLabel(), $this->categories));
    }
}
