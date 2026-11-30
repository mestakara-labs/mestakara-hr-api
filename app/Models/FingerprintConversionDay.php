<?php

namespace App\Models;

use App\Enums\AttendanceWriteOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu hari absensi yang DITULIS saat konversi diterapkan (tabel fingerprint_conversion_days).
 * previous_values = isi attendance_days sebelum ditulis (NULL = sebelumnya kosong), dipakai Batalkan Penerapan.
 */
#[Fillable(['fingerprint_conversion_id', 'employee_id', 'date', 'outcome', 'previous_values'])]
class FingerprintConversionDay extends Model
{
    use HasUuids;

    /** Tabel ini hanya punya created_at. */
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'outcome' => AttendanceWriteOutcome::class,
            'previous_values' => 'array',
        ];
    }

    public function conversion(): BelongsTo
    {
        return $this->belongsTo(FingerprintConversion::class, 'fingerprint_conversion_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
