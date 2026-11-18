<?php

namespace App\Http\Resources\Organization;

use App\Models\SubUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sub unit, sesuai SubUnitResource di front end (types/api/sub-unit.ts).
 * Controller wajib memuat jumlah placement_objects_count & active_assignments_count (lihat SubUnitController::counts).
 *
 * @mixin SubUnit
 */
class SubUnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'afdeling_code' => $this->afdeling_code,
            'description' => $this->description,
            /** Jumlah penugasan jabatan AKTIF di sub unit ini. */
            'assignment_count' => (int) $this->active_assignments_count,
            /** Jumlah objek penempatan yang tersedia di sub unit ini. */
            'object_count' => (int) $this->placement_objects_count,
        ];
    }

    /**
     * Ringkasan sub unit untuk ditempel di data lain (mis. akun login). null = tanpa sub unit.
     *
     * @return array{id: string, name: string, afdeling_code: string|null}|null
     */
    public static function summary(?SubUnit $subUnit): ?array
    {
        return $subUnit === null ? null : ['id' => $subUnit->id, 'name' => $subUnit->name, 'afdeling_code' => $subUnit->afdeling_code];
    }
}
