<?php

namespace App\Http\Resources\Account;

use App\Http\Resources\Organization\SubUnitResource;
use App\Models\User;
use App\Services\Account\ManagedEmployeeService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Akun login di menu Manajemen Role (/admin-accounts). Controller wajib memuat relasi self::RELATIONS.
 *
 *   { id, employee: {id, name, registration_number} | null, nik, name, email, role,
 *     sub_unit: {id, name, afdeling_code} | null, managed_employees: {total, in_sub_unit, other_sub_units} | null,
 *     is_active, deactivated_at, last_login_at, created_at }
 *
 * @mixin User
 */
class UserAccountResource extends JsonResource
{
    /** Relasi yang dibaca resource ini. */
    public const RELATIONS = ['employee', 'subUnit', ...ManagedEmployeeService::RELATIONS];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Karyawan pemilik akun; null untuk akun awal dari seeder. */
            'employee' => $this->employee === null ? null : [
                'id' => $this->employee->id,
                'name' => $this->employee->name,
                'registration_number' => $this->employee->registration_number,
            ],
            /** NIK disalin dari data karyawan (dipakai untuk login); null kalau karyawan tidak punya NIK. */
            'nik' => $this->nik,
            'name' => $this->name,
            'email' => $this->email,
            /** @var string "Superadmin" atau "Admin Sub Unit". */
            'role' => $this->role?->value,
            'sub_unit' => SubUnitResource::summary($this->subUnit),
            /**
             * Ringkasan karyawan dikelola (Admin Sub Unit); null untuk Superadmin. in_sub_unit = karyawan yang sub unit
             * jabatan utamanya hari ini = sub unit akun; other_sub_units = sisanya.
             *
             * @var array{total: int, in_sub_unit: int, other_sub_units: int}|null
             */
            'managed_employees' => ManagedEmployeeService::summaryOf($this->resource),
            'is_active' => $this->is_active,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
