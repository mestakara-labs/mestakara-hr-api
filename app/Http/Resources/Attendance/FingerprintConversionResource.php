<?php

namespace App\Http\Resources\Attendance;

use App\Enums\FingerprintConversionStatus;
use App\Models\FingerprintConversion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu konversi finger print (FingerprintConversion di kontrak). Muat relasi subUnit, creator, applier.
 * action_count dihitung FingerprintMatcher (hanya draf; konversi diterapkan = 0), diisi lewat withActionCount().
 *
 * @mixin FingerprintConversion
 */
class FingerprintConversionResource extends JsonResource
{
    private int $actionCount = 0;

    public function withActionCount(int $actionCount): static
    {
        $this->actionCount = $actionCount;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $result = $this->apply_result;

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            /** Ada ID mesin yang perlu tindak lanjut (tidak dikenal / nama berbeda). */
            'needs_action' => $this->status === FingerprintConversionStatus::Draft && $this->actionCount > 0,
            'action_count' => $this->status === FingerprintConversionStatus::Draft ? $this->actionCount : 0,
            'file_name' => $this->file_name,
            'file_size' => $this->file_size,
            'period' => $this->period,
            'employee_category' => $this->employee_category->value,
            'sub_unit' => $this->subUnit === null ? null : ['id' => $this->subUnit->id, 'name' => $this->subUnit->name],
            'file_period_start' => $this->file_period_start->toDateString(),
            'file_period_end' => $this->file_period_end->toDateString(),
            'printed_at' => $this->printed_at?->toDateString(),
            /** Rentang file berada di bulan periode (file beda periode ditolak saat unggah, jadi selalu true). */
            'period_matches' => $this->file_period_start->format('Y-m') === $this->period && $this->file_period_end->format('Y-m') === $this->period,
            'machine_id_count' => $this->machine_id_count,
            'ids_with_scan' => $this->ids_with_scan,
            'total_scans' => $this->total_scans,
            /** Dari hasil penerapan terakhir; null = belum pernah diterapkan. */
            'employees_filled' => $result['employees_filled'] ?? null,
            'k_days' => $result['k_days'] ?? null,
            'uploaded_by' => $this->creator === null ? null : ['id' => $this->creator->id, 'name' => $this->creator->name],
            'created_at' => $this->created_at?->toIso8601String(),
            'applied_at' => $this->applied_at?->toIso8601String(),
            'applied_by' => $this->applier === null ? null : ['id' => $this->applier->id, 'name' => $this->applier->name],
        ];
    }
}
