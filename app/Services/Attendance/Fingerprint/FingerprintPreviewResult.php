<?php

namespace App\Services\Attendance\Fingerprint;

/**
 * Hasil FingerprintPreview::build().
 *
 *   dates    SELURUH tanggal periode "YYYY-MM-DD" (tanggal di luar rentang file: sel flag outside_file)
 *   rows     per karyawan tercocokkan (dikunci id karyawan); kunci berawalan "_" hanya untuk internal
 *   summary  ringkasan pratinjau (kontrak B5)
 *   writes   penulisan saat diterapkan: values null = kosongkan, ['status_code' => K/L] = tulis
 *   rules    pengaturan yang dipakai (disalin ke rules_snapshot saat diterapkan)
 */
final readonly class FingerprintPreviewResult
{
    /**
     * @param  list<string>  $dates
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, int>  $summary
     * @param  list<array{employee_id: string, date: string, values: array{status_code: string}|null}>  $writes
     * @param  array{night_shift_carry_over: bool}  $rules
     */
    public function __construct(
        public array $dates,
        public array $rows,
        public array $summary,
        public array $writes,
        public array $rules,
    ) {}
}
