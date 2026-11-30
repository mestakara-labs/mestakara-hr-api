<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris file mesin = satu ID mesin (tabel fingerprint_conversion_scans).
 * scans: {"YYYY-MM-DD": ["HH:MM", ...]} hanya tanggal yang berisi, urut jam, apa adanya dari file (belum digeser).
 */
#[Fillable(['fingerprint_conversion_id', 'row_number', 'machine_id', 'machine_name', 'scans'])]
class FingerprintConversionScan extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'scans' => 'array',
        ];
    }

    public function conversion(): BelongsTo
    {
        return $this->belongsTo(FingerprintConversion::class, 'fingerprint_conversion_id');
    }
}
