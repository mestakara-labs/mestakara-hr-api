<?php

namespace App\Support;

use App\Models\Employee;
use DateTimeInterface;

/**
 * DATA PENTING karyawan: hanya boleh diubah akun dengan ability karyawan.ubah-data-penting (Admin SDM).
 *
 * Admin Sub Unit boleh TIDAK MENGIRIM isian ini saat mengubah karyawan (nilai tersimpan tetap), atau mengirimnya
 * asalkan nilainya SAMA dengan yang tersimpan. Nilai yang berbeda ditolak 422 per isian,
 * mis. {"nik": ["Hanya Superadmin yang dapat mengubah NIK"]}.
 * Rekening bank, cost center, dan skema upah punya endpoint sendiri yang sudah ditolak 403.
 */
class ImportantEmployeeFields
{
    /** [isian => label] */
    public const FIELDS = [
        'nik' => 'NIK',
        'registration_number' => 'No. Registrasi',
        'employment_status' => 'Status Karyawan',
        'hire_date' => 'Tanggal Masuk',
    ];

    /**
     * Pesan untuk setiap data penting yang dikirim dengan nilai berbeda dari yang tersimpan: [isian => pesan].
     *
     * @param  array<string, mixed>  $input  isian form
     * @return array<string, string>
     */
    public static function changeErrors(Employee $employee, array $input): array
    {
        $errors = [];
        foreach (self::FIELDS as $field => $label) {
            if (array_key_exists($field, $input) && self::normalize($input[$field]) !== self::stored($employee, $field)) {
                $errors[$field] = "Hanya Superadmin yang dapat mengubah {$label}";
            }
        }

        return $errors;
    }

    /** Nilai tersimpan sebagai teks (tanggal = YYYY-MM-DD); kosong = null. */
    private static function stored(Employee $employee, string $field): ?string
    {
        $value = $employee->getAttribute($field);

        return self::normalize($value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value);
    }

    /** Teks tanpa spasi di awal/akhir; kosong = null. */
    private static function normalize(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
