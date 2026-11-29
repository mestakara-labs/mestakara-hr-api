<?php

namespace App\Models;

use App\Jobs\SendMobilePush;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Notifikasi aplikasi mobile (GET /mobile/notifications). Dikirim server: keputusan pengajuan, pengajuan baru untuk
 * atasan, pengingat atasan, slip upah terbit. Setiap baris baru juga dikirim sebagai push FCM ke HP yang terikat
 * (App\Jobs\SendMobilePush, lewat antrean setelah transaksi selesai).
 */
#[Fillable(['user_id', 'type', 'title', 'body', 'data', 'read_at'])]
class MobileNotification extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::created(function (self $notification) {
            dispatch(SendMobilePush::forNotification($notification))->afterCommit();
        });
    }

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Kirim ke akun karyawan (kalau punya akun aktif). */
    public static function toEmployee(?Employee $employee, string $type, string $title, string $body, array $data = []): void
    {
        $user = $employee === null ? null : User::query()->where('employee_id', $employee->id)->where('is_active', true)->first();
        if ($user !== null) {
            self::query()->create(['user_id' => $user->id, 'type' => $type, 'title' => $title, 'body' => mb_substr($body, 0, 500), 'data' => $data]);
        }
    }
}
