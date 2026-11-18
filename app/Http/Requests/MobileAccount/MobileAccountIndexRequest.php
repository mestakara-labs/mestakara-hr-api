<?php

namespace App\Http\Requests\MobileAccount;

use App\Enums\EmploymentStatus;
use App\Services\Mobile\MobileAccountDirectory;
use App\Support\SubUnitAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /mobile-accounts?search=&filter=&employment_status=&sub_unit_id=&capability=&page=&per_page=
 * per_page = angka (bawaan 25, maks 200) atau "all".
 */
class MobileAccountIndexRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Nama, NIK, No. Registrasi, email, atau username. */
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', Rule::in(MobileAccountDirectory::FILTERS)],
            'employment_status' => ['nullable', Rule::in(EmploymentStatus::values())],
            'sub_unit_id' => ['nullable', 'string', 'exists:sub_units,id'],
            'capability' => ['nullable', Rule::in(MobileAccountDirectory::CAPABILITY_FILTERS)],
            'page' => ['nullable', 'integer', 'min:1'],
            /** Angka atau "all". */
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ];
    }

    protected function passedValidation(): void
    {
        if (filled($this->input('sub_unit_id'))) {
            app(SubUnitAccess::class)->ensureSubUnit($this->input('sub_unit_id'));
        }
    }

    /** @return array{search?: ?string, filter?: ?string, employment_status?: ?string, sub_unit_id?: ?string, capability?: ?string} */
    public function filters(): array
    {
        return $this->safe()->only(['search', 'filter', 'employment_status', 'sub_unit_id', 'capability']);
    }
}
