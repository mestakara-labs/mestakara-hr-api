<?php

namespace App\Http\Resources\Auth;

use App\Http\Resources\Organization\SubUnitResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Data user login (respons /login dan /me), sesuai UserResource di front end (types/api/user.ts).
 *
 *   { id, nik, name, email, position, unit_name, role, sub_unit: {id, name, afdeling_code} | null, abilities: string[] }
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nik' => $this->nik,
            'name' => $this->name,
            'email' => $this->email,
            // Field lama (berisi nama peran), dipertahankan supaya front end lama tidak rusak. Pakai `role`.
            'position' => $this->role?->value,
            'unit_name' => config('hr.unit_name'),
            /** @var string Peran: "Superadmin" atau "Admin Sub Unit". */
            'role' => $this->role?->value,
            /** Sub unit akun Admin Sub Unit; null untuk Superadmin. */
            'sub_unit' => SubUnitResource::summary($this->subUnit),
            /**
             * Ability yang dimiliki, mis. ["dashboard.lihat", "karyawan.lihat"]. Front end hanya membaca daftar ini.
             *
             * @var list<string>
             */
            'abilities' => $this->abilityValues(),
        ];
    }

    /**
     * Ringkasan akun penyimpan terakhir sebuah data (absensi, lembur). Butuh relasi subUnit akun. null = tanpa akun
     * (mis. data lama / sistem).
     *
     * @return array{id: string, name: string, role: string|null, sub_unit_name: string|null}|null
     */
    public static function updater(?User $user): ?array
    {
        return $user === null ? null : [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $user->role?->value,
            'sub_unit_name' => $user->subUnit?->name,
        ];
    }
}
