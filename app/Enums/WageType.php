<?php

namespace App\Enums;

/** Jenis upah Karyawan Casual & Daily Worker (employee_wage_schemes.wage_type). */
enum WageType: string
{
    use HasValues;

    /** Dibayar per hari kerja (kode K) */
    case Daily = 'Harian';
    /** Dibayar tetap sebulan (dulu "Flat Bulanan") */
    case Monthly = 'Bulanan';

    /** Nama lama yang masih diterima di file impor skema upah: [nama lama => jenis]. */
    private const ALIASES = ['flat bulanan' => self::Monthly];

    /** Jenis dari teks (tanpa membedakan huruf besar/kecil, termasuk nama lama); null = tidak dikenal. */
    public static function fromText(string $text): ?self
    {
        $text = mb_strtolower(trim($text));
        foreach (self::cases() as $case) {
            if (mb_strtolower($case->value) === $text) {
                return $case;
            }
        }

        return self::ALIASES[$text] ?? null;
    }
}
