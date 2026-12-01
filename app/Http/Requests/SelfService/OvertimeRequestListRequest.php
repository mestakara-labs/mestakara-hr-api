<?php

namespace App\Http\Requests\SelfService;

use App\Enums\EmploymentStatus;
use App\Enums\SelfServiceStatus;
use App\Services\SelfService\OvertimeApprovalService;
use App\Support\SubUnitAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query Approval Lembur (GET /overtime-requests, /summary, /export):
 *
 *   filter halaman  date_from, date_to (tanggal lembur), sub_unit_id
 *   query umum      search (nama / NIK / No. Registrasi / nomor), division_id, work_group_id, placement_object_id,
 *                   sort (employee|date|approved_cost|submitted_at, awalan - = turun; bawaan -submitted_at), page, per_page
 *   judul kolom     status[] (approved = disetujui yang masih berlaku; replaced = disetujui yang sudah diganti), employment_status[], position_title[], division_name[], sub_unit_ids[],
 *                   placement_object_name[], work_group_name[], supervisor_name[], supervisor_decision[]
 *                   (boleh satu nilai tanpa [], atau dipisah koma; salah satu cocok)
 *
 * Identitas karyawan dinilai PADA tanggal lembur.
 */
class OvertimeRequestListRequest extends FormRequest
{
    private const LIST_FIELDS = [
        'status', 'employment_status', 'position_title', 'division_name', 'sub_unit_ids', 'placement_object_name',
        'work_group_name', 'supervisor_name', 'supervisor_decision',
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
        $names = ['nullable', 'array'];

        return [
            /** @example 2026-11-01 */
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            /** @example 2026-11-30 */
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sub_unit_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'division_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'placement_object_id' => ['nullable', 'string'],
            'status' => $names,
            'status.*' => [Rule::in([
                SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value,
                SelfServiceStatus::Approved->value, SelfServiceStatus::Rejected->value, OvertimeApprovalService::STATUS_REPLACED,
            ])],
            'employment_status' => $names,
            'employment_status.*' => [Rule::in(EmploymentStatus::values())],
            'position_title' => $names,
            'position_title.*' => ['string', 'max:150'],
            'division_name' => $names,
            'division_name.*' => ['string', 'max:150'],
            'sub_unit_ids' => $names,
            'sub_unit_ids.*' => ['string'],
            'placement_object_name' => $names,
            'placement_object_name.*' => ['string', 'max:150'],
            'work_group_name' => $names,
            'work_group_name.*' => ['string', 'max:150'],
            'supervisor_name' => $names,
            'supervisor_name.*' => ['string', 'max:150'],
            'supervisor_decision' => $names,
            'supervisor_decision.*' => [Rule::in(['approved', 'rejected', 'pending'])],
            'sort' => ['nullable', Rule::in([...OvertimeApprovalService::SORTS, ...array_map(fn (string $sort) => "-{$sort}", OvertimeApprovalService::SORTS)])],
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

    /**
     * @param  bool  $withStatus  false = ringkasan (tanpa saringan status)
     * @return array<string, mixed>
     */
    public function filters(bool $withStatus = true): array
    {
        $filters = [
            'date_from' => $this->input('date_from'),
            'date_to' => $this->input('date_to'),
            'sub_unit_id' => $this->input('sub_unit_id') ?: null,
            'search' => trim((string) $this->input('search')) ?: null,
            'division_id' => $this->input('division_id') ?: null,
            'work_group_id' => $this->input('work_group_id') ?: null,
            'placement_object_id' => $this->input('placement_object_id') ?: null,
            'sort' => $this->input('sort') ?? '-submitted_at',
        ];
        foreach (self::LIST_FIELDS as $field) {
            $filters[$field] = array_values(array_unique((array) $this->input($field, [])));
        }
        if (! $withStatus) {
            $filters['status'] = [];
        }

        return $filters;
    }
}
