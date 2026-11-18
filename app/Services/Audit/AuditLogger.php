<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Models\AuditLog;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;

/**
 * PENCATAT LOG AUDIT. Dipakai trait App\Models\Concerns\Auditable (dibuat / diubah / dihapus otomatis) dan langsung
 * untuk kejadian lain (login, kunci & buka periode, unggah absensi):
 *
 *   AuditLogger::record(AuditAction::Locked, AuditEntity::PayrollPeriod, '2026-10', 'Periode Upah Oktober 2026');
 *
 * Pengguna = akun yang sedang login (atau $user); tanpa login = "Sistem" (mis. perintah harian).
 */
class AuditLogger
{
    public const SYSTEM_NAME = 'Sistem';

    /** Pencatatan dimatikan sementara (mis. seeder data awal), lihat withoutAuditing(). */
    private static bool $disabled = false;

    /** Jalankan $callback tanpa mencatat log audit (data awal dari seeder bukan perubahan pengguna). */
    public static function withoutAuditing(callable $callback): mixed
    {
        $before = self::$disabled;
        self::$disabled = true;

        try {
            return $callback();
        } finally {
            self::$disabled = $before;
        }
    }

    public static function isEnabled(): bool
    {
        return ! self::$disabled;
    }

    /**
     * @param  list<array{field: string, old_value: ?string, new_value: ?string}>|null  $changes
     */
    public static function record(
        AuditAction $action,
        AuditEntity $entity,
        ?string $entityId,
        ?string $entityLabel,
        ?array $changes = null,
        ?User $user = null,
    ): AuditLog {
        $user ??= auth()->user();

        return AuditLog::create([
            'user_id' => $user?->id,
            'user_name' => $user?->name ?? self::SYSTEM_NAME,
            'role' => $user?->role?->value,
            'sub_unit_id' => $user?->sub_unit_id,
            'action' => $action,
            'entity_type' => $entity,
            'entity_id' => $entityId,
            'entity_label' => $entityLabel === null ? null : mb_substr($entityLabel, 0, 255),
            'changes' => $changes,
            'ip_address' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
            'created_at' => now(),
        ]);
    }

    /** Satu baris perubahan: nilai lama -> baru sebagai teks. */
    public static function change(string $field, mixed $oldValue, mixed $newValue): array
    {
        return ['field' => $field, 'old_value' => self::text($oldValue), 'new_value' => self::text($newValue)];
    }

    /** Nilai apa pun sebagai teks yang mudah dibaca: tanggal "YYYY-MM-DD", enum = nilainya, benar/salah = "ya"/"tidak". */
    public static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof DateTimeInterface => $value->format('H:i:s') === '00:00:00' ? $value->format('Y-m-d') : $value->format('Y-m-d H:i:s'),
            is_bool($value) => $value ? 'ya' : 'tidak',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
            default => (string) $value,
        };
    }
}
