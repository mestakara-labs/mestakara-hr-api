<?php

namespace App\Http\Resources\Audit;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu entri log audit. Nama, peran, & sub unit pengguna adalah salinan SAAT kejadian. Controller memuat relasi subUnit.
 *
 *   { id, user: {id, name, role, sub_unit_name}, action, entity_type, entity_type_label, entity_id, entity_label,
 *     changes: [{field, old_value, new_value}], ip_address, created_at }
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** user.id null = proses sistem (mis. perintah harian) atau akun yang sudah dihapus. */
            'user' => [
                'id' => $this->user_id,
                'name' => $this->user_name,
                'role' => $this->role,
                'sub_unit_name' => $this->subUnit?->name,
            ],
            /** dibuat / diubah / dihapus / dikunci / dibuka / login / diunggah */
            'action' => $this->action->value,
            /** Kode jenis data, mis. "karyawan" (untuk filter). */
            'entity_type' => $this->entity_type->value,
            /** Nama jenis data, mis. "Karyawan". */
            'entity_type_label' => $this->entity_type->label(),
            'entity_id' => $this->entity_id,
            'entity_label' => $this->entity_label,
            /** @var list<array{field: string, old_value: string|null, new_value: string|null}> */
            'changes' => $this->changes ?? [],
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
