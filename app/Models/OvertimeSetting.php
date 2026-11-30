<?php

namespace App\Models;

use App\Enums\EmployeeCategory;
use App\Models\Concerns\Auditable;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengaturan Lembur (tabel overtime_settings, SATU baris). Ambil selalu lewat OvertimeSetting::current().
 * Penanda tangan SPKL & Daftar Upah diatur terpisah di Penanda Tangan (SignatureSetting).
 *
 * Pengali per kategori karyawan:
 *   Casual & Daily Worker   SEMUA jam × pengali jam pertama (pengali jam berikutnya tidak dipakai)
 *   Tetap & PKWT            jam pertama × pengali jam pertama, jam ke-2 dst. × pengali jam berikutnya
 */
#[Fillable([
    'hourly_divisor', 'first_hour_multiplier', 'next_hour_multiplier', 'max_hours_per_day', 'max_hours_per_week',
    'rounding', 'dw_default_start_time', 'dw_default_description', 'time_step_minutes', 'updated_by',
])]
class OvertimeSetting extends Model
{
    use Auditable, HasUuids;

    /** Nilai bawaan saat pengaturan pertama kali dibuat. */
    public const DEFAULTS = [
        'hourly_divisor' => 173,
        'first_hour_multiplier' => 1.5,
        'next_hour_multiplier' => 2,
        'max_hours_per_day' => 4,
        'max_hours_per_week' => 18,
        'rounding' => 100,
        'dw_default_start_time' => '17:00',
        'dw_default_description' => null,   // tidak ada teks bawaan, wajib diisi admin
        'time_step_minutes' => 15,
    ];

    protected function casts(): array
    {
        return [
            'first_hour_multiplier' => 'float',
            'next_hour_multiplier' => 'float',
        ];
    }

    /** Pengaturan yang berlaku (dibuat dengan nilai bawaan kalau belum ada). */
    public static function current(): self
    {
        // Baris bawaan yang dibuat otomatis saat pertama dibaca bukan perubahan pengguna: tidak dicatat di log audit.
        return self::query()->with('updater')->first()
            ?? AuditLogger::withoutAuditing(fn () => self::create(self::DEFAULTS))->load('updater');
    }

    /** Pengali jam ke-2 dst.: Casual & Daily Worker = pengali jam pertama; Tetap & PKWT (dan status lain) = pengali jam berikutnya. */
    public function nextHourMultiplierFor(?EmployeeCategory $category): float
    {
        return $category?->isDailyWage() === true ? $this->first_hour_multiplier : $this->next_hour_multiplier;
    }

    /** Jam dibayar = min(jam, 1) × pengali jam pertama + max(jam − 1, 0) × pengali jam ke-2 dst. kategori itu. */
    public function paidHours(float $hours, ?EmployeeCategory $category): float
    {
        return min($hours, 1) * $this->first_hour_multiplier + max($hours - 1, 0) * $this->nextHourMultiplierFor($category);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
