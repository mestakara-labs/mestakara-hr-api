<?php

namespace App\Services\Attendance\Fingerprint;

use Illuminate\Support\Carbon;

/**
 * Isi file mesin finger print yang sudah dibaca FingerprintFileReader.
 *
 * rows: satu per ID mesin, urut seperti di file. scans hanya berisi tanggal DI DALAM rentang file yang punya jam,
 * jam "HH:MM" urut naik tanpa duplikat (belum digeser aturan shift malam).
 */
final readonly class FingerprintFile
{
    /**
     * @param  list<array{row_number: int, machine_id: string, machine_name: ?string, scans: array<string, list<string>>}>  $rows
     */
    public function __construct(
        public Carbon $periodStart,
        public Carbon $periodEnd,
        public ?Carbon $printedAt,
        public array $rows,
    ) {}

    /** "YYYY-MM" bila rentang file berada di satu bulan, selain itu null. */
    public function month(): ?string
    {
        return $this->periodStart->format('Y-m') === $this->periodEnd->format('Y-m') ? $this->periodStart->format('Y-m') : null;
    }

    public function idsWithScan(): int
    {
        return count(array_filter($this->rows, fn (array $row) => $row['scans'] !== []));
    }

    public function totalScans(): int
    {
        return array_sum(array_map(
            fn (array $row) => array_sum(array_map('count', $row['scans'])),
            $this->rows,
        ));
    }
}
