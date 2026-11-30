<?php

namespace App\Models;

use App\Enums\MachineIdMatchMethod;
use App\Models\Concerns\Auditable;
use Database\Factories\MachineIdMappingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pasangan ID mesin finger print -> karyawan yang DISIMPAN admin (tabel machine_id_mappings). Hanya pengecualian:
 * ID yang sama dengan No. Registrasi karyawan cocok otomatis tanpa baris di sini. Pasangan tersimpan MENANG atas
 * No. Registrasi. employee_id NULL = ID diabaikan. machine_id unik global.
 */
#[Fillable(['machine_id', 'machine_name', 'employee_id', 'match_method', 'origin_conversion_id', 'created_by', 'updated_by'])]
class MachineIdMapping extends Model
{
    /** @use HasFactory<MachineIdMappingFactory> */
    use Auditable, HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'match_method' => MachineIdMatchMethod::class,
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function originConversion(): BelongsTo
    {
        return $this->belongsTo(FingerprintConversion::class, 'origin_conversion_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Mis. "ID 1218 → YANTO ANGGARA" atau "ID 9001 (diabaikan)". */
    public function auditLabel(): ?string
    {
        $employee = $this->employee_id === null ? null : $this->employee;

        return 'ID '.$this->machine_id.($employee === null ? ' (diabaikan)' : ' → '.$employee->name);
    }

    public function auditExcluded(): array
    {
        return ['created_by', 'updated_by'];
    }
}
