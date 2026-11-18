<?php

namespace App\Models;

use App\Enums\AccountEventType;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu kejadian di riwayat akun (tabel user_account_events). Hanya ditambah. */
#[Fillable(['user_id', 'event', 'actor_id', 'actor_name', 'device_name', 'note', 'created_at'])]
class UserAccountEvent extends Model
{
    use AppendOnly, HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'event' => AccountEventType::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Catat satu kejadian. Pelaku = akun yang sedang login (null = karyawan sendiri / sistem). */
    public static function record(User $user, AccountEventType $event, ?string $deviceName = null, ?string $note = null, ?User $actor = null): self
    {
        $actor ??= auth()->user();

        return self::query()->create([
            'user_id' => $user->id,
            'event' => $event,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'device_name' => $deviceName,
            'note' => $note === null ? null : mb_substr($note, 0, 255),
        ]);
    }
}
