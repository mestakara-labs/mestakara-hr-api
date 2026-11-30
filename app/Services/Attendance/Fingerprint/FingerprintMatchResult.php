<?php

namespace App\Services\Attendance\Fingerprint;

use App\Services\Attendance\PeriodEmployee;
use Illuminate\Support\Collection;

/**
 * Hasil pencocokan ID mesin satu konversi (FingerprintMatcher::match).
 *
 *   rows      satu per ID mesin, urut seperti di file (bentuk respons /matches)
 *   summary   jumlah per hasil + karyawan tanpa data finger print
 *   matched   karyawan TERCOCOKKAN (auto_registration / saved_mapping, ada scan, dalam kategori & jangkauan),
 *             dikunci id karyawan; jam scan beberapa ID untuk karyawan yang sama disatukan
 *   inScope   semua karyawan kategori itu yang aktif di periode & terlihat akun login (dasar pratinjau & KPI)
 */
final readonly class FingerprintMatchResult
{
    /**
     * @param  list<array{machine_id: string, machine_name: ?string, employee: ?array<string, mixed>, scan_days: int, result: string}>  $rows
     * @param  array<string, mixed>  $summary
     * @param  array<string, array{employee: PeriodEmployee, machine_ids: list<string>, scans: array<string, list<string>>}>  $matched
     * @param  Collection<string, PeriodEmployee>  $inScope
     */
    public function __construct(
        public array $rows,
        public array $summary,
        public array $matched,
        public Collection $inScope,
    ) {}

    /** Jumlah ID yang perlu tindak lanjut admin (ID tidak dikenal + nama berbeda). */
    public function actionCount(): int
    {
        return $this->summary['unknown_count'] + $this->summary['name_mismatch_count'];
    }
}
