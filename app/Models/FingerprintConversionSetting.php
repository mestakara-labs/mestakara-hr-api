<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pengaturan aturan Konversi Finger Print (tabel fingerprint_conversion_settings, SATU baris).
 * Ambil selalu lewat FingerprintConversionSetting::current().
 *
 *   night_shift_carry_over  scan pulang shift malam di tanggal d dihitung untuk d-1, mengikuti Jadwal Kerja (bukan jam tetap)
 */
#[Fillable(['night_shift_carry_over', 'updated_by'])]
class FingerprintConversionSetting extends Model
{
    use Auditable, HasUuids;

    /** Nilai bawaan saat pengaturan pertama kali dibuat. */
    public const DEFAULTS = [
        'night_shift_carry_over' => true,
    ];

    protected function casts(): array
    {
        return [
            'night_shift_carry_over' => 'boolean',
        ];
    }

    /** Pengaturan yang berlaku (dibuat dengan nilai bawaan kalau belum ada). */
    public static function current(): self
    {
        // Baris bawaan yang dibuat otomatis saat pertama dibaca bukan perubahan pengguna: tidak dicatat di log audit.
        return self::query()->with('updater')->first()
            ?? AuditLogger::withoutAuditing(fn () => self::create(self::DEFAULTS))->load('updater');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function auditExcluded(): array
    {
        return ['updated_by'];
    }
}
