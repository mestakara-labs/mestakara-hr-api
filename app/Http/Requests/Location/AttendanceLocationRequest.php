<?php

namespace App\Http\Requests\Location;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Isian Lokasi Absen (POST & PUT /attendance-locations):
 *   { name, sub_unit_id?, latitude, longitude, radius_m (10–2000), is_active, notes?, work_group_ids?: [] }
 * work_group_ids tidak dikirim = regu tidak diubah; [] = lepas dari semua regu.
 */
class AttendanceLocationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** @example Blok Teh 12 */
            'name' => ['required', 'string', 'max:150'],
            /** Hanya bantu pencarian; lokasi boleh dipakai regu sub unit mana pun. */
            'sub_unit_id' => ['nullable', 'string', 'exists:sub_units,id'],
            /** @example -6.7710000 */
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            /** @example 107.6105000 */
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_m' => ['required', 'integer', 'between:10,2000'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'work_group_ids' => ['sometimes', 'array'],
            'work_group_ids.*' => ['string', 'exists:work_groups,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama lokasi wajib diisi',
            'latitude.required' => 'Titik lokasi wajib dipilih',
            'longitude.required' => 'Titik lokasi wajib dipilih',
            'latitude.between' => 'Latitude harus di antara -90 dan 90',
            'longitude.between' => 'Longitude harus di antara -180 dan 180',
            'radius_m.required' => 'Radius wajib diisi',
            'radius_m.between' => 'Radius harus 10–2000 meter',
            'work_group_ids.*.exists' => 'Regu tidak ditemukan',
            'sub_unit_id.exists' => 'Sub unit tidak ditemukan',
        ];
    }

    /** @return array<string, mixed> */
    public function locationData(): array
    {
        return [
            'name' => trim((string) $this->input('name')),
            'sub_unit_id' => $this->input('sub_unit_id') ?: null,
            'latitude' => round((float) $this->input('latitude'), 7),
            'longitude' => round((float) $this->input('longitude'), 7),
            'radius_m' => (int) $this->input('radius_m'),
            'is_active' => $this->boolean('is_active', true),
            'notes' => $this->input('notes') ?: null,
        ];
    }

    /** @return list<string>|null */
    public function workGroupIds(): ?array
    {
        return $this->has('work_group_ids') ? array_values(array_unique((array) $this->input('work_group_ids'))) : null;
    }
}
