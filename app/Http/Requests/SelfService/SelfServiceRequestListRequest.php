<?php

namespace App\Http\Requests\SelfService;

use App\Enums\SelfServiceStatus;
use App\Services\SelfService\SelfServiceRequestQuery;
use App\Support\SubUnitAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query Approval Izin/Cuti (GET /self-service-requests, /summary, /export):
 *
 *   filter halaman  period=YYYY-MM | date_from, date_to (pengajuan yang tanggalnya beririsan), sub_unit_id
 *   query umum      search, employment_status, division_id, work_group_id, placement_object_id, sort, page, per_page
 *   judul kolom     type[], status[], position_title[], sub_unit_ids[], placement_object_name[], work_group_name[],
 *                   supervisor_name[], supervisor_decision[] (approved|rejected|pending)
 *                   (boleh satu nilai tanpa [], atau dipisah koma; salah satu cocok)
 *
 * Jabatan / penempatan / regu dinilai PADA tanggal mulai pengajuan. Lembur tidak termasuk (punya Approval Lembur).
 */
class SelfServiceRequestListRequest extends FormRequest
{
    private const LIST_FIELDS = [
        'type', 'status', 'position_title', 'sub_unit_ids', 'placement_object_name', 'work_group_name', 'supervisor_name', 'supervisor_decision',
    ];

    protected function prepareForValidation(): void
    {
        $lists = [];
        foreach (self::LIST_FIELDS as $field) {
            if ($this->has($field) && ! is_array($this->input($field))) {
                $lists[$field] = array_values(array_filter(explode(',', (string) $this->input($field)), 'strlen'));
            }
        }
        $this->merge($lists);
    }

    public function rules(): array
    {
        return [
            'period' => ['nullable', 'date_format:Y-m'],
            /** @example 2026-11-01 */
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            /** @example 2026-11-30 */
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sub_unit_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', 'string', 'max:30'],
            'division_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'placement_object_id' => ['nullable', 'string'],
            'type' => ['nullable', 'array'],
            'type.*' => [Rule::in(SelfServiceRequestQuery::WEB_TYPES)],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::in(SelfServiceStatus::values())],
            'position_title' => ['nullable', 'array'],
            'position_title.*' => ['string', 'max:150'],
            'sub_unit_ids' => ['nullable', 'array'],
            'sub_unit_ids.*' => ['string'],
            'placement_object_name' => ['nullable', 'array'],
            'placement_object_name.*' => ['string', 'max:150'],
            'work_group_name' => ['nullable', 'array'],
            'work_group_name.*' => ['string', 'max:150'],
            'supervisor_name' => ['nullable', 'array'],
            'supervisor_name.*' => ['string', 'max:150'],
            'supervisor_decision' => ['nullable', 'array'],
            'supervisor_decision.*' => [Rule::in(['approved', 'rejected', 'pending'])],
            'sort' => ['nullable', Rule::in([...SelfServiceRequestQuery::SORTS, ...array_map(fn (string $sort) => "-{$sort}", SelfServiceRequestQuery::SORTS)])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ];
    }

    protected function passedValidation(): void
    {
        $access = app(SubUnitAccess::class);
        if (filled($this->input('sub_unit_id'))) {
            $access->ensureSubUnit($this->input('sub_unit_id'));
        }
        $access->ensureSubUnits(array_values((array) $this->input('sub_unit_ids', [])));
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $filters = [
            'period' => $this->input('period'),
            'date_from' => $this->input('date_from'),
            'date_to' => $this->input('date_to') ?? $this->input('date_from'),
            'sub_unit_id' => $this->input('sub_unit_id') ?: null,
            'search' => trim((string) $this->input('search')) ?: null,
            'employment_status' => $this->input('employment_status') ?: null,
            'division_id' => $this->input('division_id') ?: null,
            'work_group_id' => $this->input('work_group_id') ?: null,
            'placement_object_id' => $this->input('placement_object_id') ?: null,
            'sort' => $this->input('sort') ?? '-submitted_at',
        ];
        foreach (self::LIST_FIELDS as $field) {
            $filters[$field] = array_values(array_unique((array) $this->input($field, [])));
        }

        return $filters;
    }
}
