<?php

namespace App\Models;

use App\Enums\FingerprintConversionStatus;
use App\Enums\FingerprintEmployeeGroup;
use App\Support\DataPeriod;
use Database\Factories\FingerprintConversionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu konversi file mesin finger print (tabel fingerprint_conversions) untuk satu periode + kelompok
 * (Casual / Daily Worker / Semua, lihat FingerprintEmployeeGroup) (+ sub unit).
 * Isi file disimpan sekali di fingerprint_conversion_scans; pencocokan & pratinjau dihitung ulang setiap dibuka.
 * Ditulis lewat App\Services\Attendance\Fingerprint\*, bukan langsung.
 */
#[Fillable([
    'period', 'employee_category', 'sub_unit_id', 'status', 'file_name', 'file_size', 'file_path',
    'file_period_start', 'file_period_end', 'printed_at', 'machine_id_count', 'ids_with_scan', 'total_scans',
    'rules_snapshot', 'apply_result', 'superseded_by_id', 'created_by', 'applied_by', 'applied_at',
])]
class FingerprintConversion extends Model
{
    /** @use HasFactory<FingerprintConversionFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'employee_category' => FingerprintEmployeeGroup::class,
            'status' => FingerprintConversionStatus::class,
            'file_size' => 'integer',
            'file_period_start' => 'date',
            'file_period_end' => 'date',
            'printed_at' => 'date',
            'machine_id_count' => 'integer',
            'ids_with_scan' => 'integer',
            'total_scans' => 'integer',
            'rules_snapshot' => 'array',
            'apply_result' => 'array',
            'applied_at' => 'datetime',
        ];
    }

    /** Isi file per ID mesin, urut seperti di file. */
    public function scans(): HasMany
    {
        return $this->hasMany(FingerprintConversionScan::class)->orderBy('row_number');
    }

    /** Hari yang ditulis saat diterapkan (untuk Batalkan Penerapan). */
    public function days(): HasMany
    {
        return $this->hasMany(FingerprintConversionDay::class);
    }

    public function subUnit(): BelongsTo
    {
        return $this->belongsTo(SubUnit::class);
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function applier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    /** Label singkat untuk log & riwayat pemetaan, mis. "Konversi Oktober 2026 · absen-okt.xlsx". */
    public function label(): string
    {
        return 'Konversi '.DataPeriod::label($this->period).' · '.$this->file_name;
    }
}
