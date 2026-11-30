<?php

namespace App\Http\Requests\Attendance;

use App\Enums\MachineIdMatchMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Simpan pasangan ID mesin hasil konfirmasi di langkah Pencocokan:
 * { conversion_id, items: [{ machine_id, machine_name?, employee_id|null, match_method }] }.
 */
class MachineIdMappingBulkRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'conversion_id' => ['required', 'uuid', 'exists:fingerprint_conversions,id'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.machine_id' => ['required', 'string', 'max:20', 'distinct'],
            'items.*.machine_name' => ['nullable', 'string', 'max:100'],
            /** Wajib kecuali match_method = ignored. */
            'items.*.employee_id' => ['nullable', 'uuid'],
            'items.*.match_method' => ['required', Rule::enum(MachineIdMatchMethod::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'conversion_id.required' => 'Konversi wajib dipilih',
            'conversion_id.exists' => 'Konversi tidak ditemukan',
            'conversion_id.uuid' => 'Konversi tidak ditemukan',
            'items.required' => 'Pilih minimal satu ID mesin',
            'items.*.machine_id.required' => 'ID mesin wajib diisi',
            'items.*.machine_id.distinct' => 'ID mesin tidak boleh dobel',
            'items.*.employee_id.uuid' => 'Karyawan tidak ditemukan',
            'items.*.match_method.required' => 'Cara pencocokan wajib diisi',
            'items.*.match_method.enum' => 'Cara pencocokan harus manual_picked, manual_name_confirmed, atau ignored',
        ];
    }
}
