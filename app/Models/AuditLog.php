<?php

namespace App\Models;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu entri log audit (tabel audit_logs). Dibuat oleh App\Services\Audit\AuditLogger; hanya ditambah.
 *
 * changes = [{field, old_value, new_value}] (nilai sebagai teks; null = kosong). Untuk unggahan berisi ringkasan.
 */
#[Fillable([
    'user_id', 'user_name', 'role', 'sub_unit_id', 'action', 'entity_type', 'entity_id', 'entity_label', 'changes',
    'ip_address', 'created_at',
])]
class AuditLog extends Model
{
    use AppendOnly, HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'entity_type' => AuditEntity::class,
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subUnit(): BelongsTo
    {
        return $this->belongsTo(SubUnit::class);
    }
}
