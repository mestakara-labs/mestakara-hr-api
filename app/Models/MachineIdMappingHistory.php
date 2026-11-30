<?php

namespace App\Models;

use App\Enums\MachineIdMappingAction;
use App\Enums\MachineIdMatchMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat satu ID mesin (tabel machine_id_mapping_histories). Dicatat per machine_id, bukan per baris pasangan,
 * supaya tetap ada setelah pasangan dilepas.
 */
#[Fillable(['machine_id', 'action', 'employee_id', 'previous_employee_id', 'match_method', 'origin_conversion_id', 'actor_id'])]
class MachineIdMappingHistory extends Model
{
    use HasUuids;

    /** Tabel ini hanya punya created_at. */
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'action' => MachineIdMappingAction::class,
            'match_method' => MachineIdMatchMethod::class,
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function previousEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'previous_employee_id');
    }

    public function originConversion(): BelongsTo
    {
        return $this->belongsTo(FingerprintConversion::class, 'origin_conversion_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
