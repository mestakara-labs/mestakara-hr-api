<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ikatan akun ke satu HP (tabel user_devices). Satu akun hanya punya SATU perangkat aktif (unbound_at kosong);
 * pindah HP lewat "Lepas ikatan HP" oleh admin. Riwayat perangkat lama tetap disimpan.
 */
#[Fillable([
    'user_id', 'device_id', 'name', 'platform', 'os_version', 'app_version', 'push_token', 'push_token_updated_at', 'bound_at', 'unbound_at',
    'unbound_reason', 'unbound_by', 'last_seen_at', 'pending_events_count', 'pending_reported_at',
])]
class UserDevice extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'bound_at' => 'datetime',
            'unbound_at' => 'datetime',
            'push_token_updated_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'pending_events_count' => 'integer',
            'pending_reported_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param  Builder<UserDevice>  $query */
    public function scopeBound(Builder $query): void
    {
        $query->whereNull('unbound_at');
    }

    /** device_id disamarkan untuk web, mis. "a1b2••••9f0e". */
    public function maskedDeviceId(): string
    {
        $id = $this->device_id;

        return mb_strlen($id) <= 8 ? str_repeat('•', mb_strlen($id)) : mb_substr($id, 0, 4).'••••'.mb_substr($id, -4);
    }
}
