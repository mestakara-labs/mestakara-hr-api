<?php

namespace App\Http\Requests\SelfService;

use App\Enums\EmploymentStatus;
use App\Support\LocalTime;
use App\Support\SubUnitAccess;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query Rekap Lembur (GET /overtime-recap, /summary, /export, /{employee}, /{employee}/export):
 *
 *   filter halaman  date_from, date_to (bawaan bulan berjalan, maks. 1 tahun), sub_unit_id, employment_status, division_id
 *   query umum      search, work_group_id, placement_object_id, sort (bawaan -total_cost), page, per_page
 *   judul kolom     employment_status[], position_title[], division_name[], sub_unit_ids[], placement_object_name[],
 *                   work_group_name[], payroll_status[] (included|not_included|locked)
 *                   (boleh satu nilai tanpa [], atau dipisah koma; salah satu cocok). employment_status satu nilai =
 *                   filter halaman (ikut membatasi active_total ringkasan).
 *   ekspor          format=xlsx|pdf, layout=per_employee|per_date, include_summary=1
 *
 * Identitas dinilai pada tanggal lembur. Admin Sub Unit: sub unitnya (sub unit lain = 403).
 */
class OvertimeRecapRequest extends FormRequest
{
    public const SORTS = ['employee', 'total_cost', 'approved_minutes', 'overtime_count'];

    public const PAYROLL_STATUSES = ['included', 'not_included', 'locked'];

    private const LIST_FIELDS = ['employment_status', 'position_title', 'division_name', 'sub_unit_ids', 'placement_object_name', 'work_group_name', 'payroll_status'];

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
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from', function (string $attribute, mixed $value, Closure $fail) {
                if ($this->filled('date_from') && strtotime((string) $value) - strtotime((string) $this->input('date_from')) > 366 * 86400) {
                    $fail('Rentang tanggal maksimal 1 tahun');
                }
            }],
            'search' => ['nullable', 'string', 'max:100'],
            'sub_unit_id' => ['nullable', 'string'],
            'employment_status' => $names,
            'employment_status.*' => [Rule::in(EmploymentStatus::values())],
            'division_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'placement_object_id' => ['nullable', 'string'],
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
            'payroll_status' => $names,
            'payroll_status.*' => [Rule::in(self::PAYROLL_STATUSES)],
            'sort' => ['nullable', Rule::in([...self::SORTS, ...array_map(fn (string $sort) => "-{$sort}", self::SORTS)])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
            'format' => ['nullable', Rule::in(['xlsx', 'pdf'])],
            'layout' => ['nullable', Rule::in(['per_employee', 'per_date'])],
            'include_summary' => ['nullable', 'boolean'],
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
     * Saringan untuk OvertimeRecap (semua saringan kolom berupa daftar).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        $month = LocalTime::today();
        $filters = [
            'date_from' => $this->input('date_from') ?? $month->copy()->startOfMonth()->toDateString(),
            'date_to' => $this->input('date_to') ?? $month->copy()->endOfMonth()->toDateString(),
            'search' => trim((string) $this->input('search')) ?: null,
            'sub_unit_id' => $this->input('sub_unit_id') ?: null,
            'division_id' => $this->input('division_id') ?: null,
            'work_group_id' => $this->input('work_group_id') ?: null,
            'placement_object_id' => $this->input('placement_object_id') ?: null,
            'sort' => $this->input('sort') ?? '-total_cost',
        ];
        foreach (self::LIST_FIELDS as $field) {
            $filters[$field] = array_values(array_unique((array) $this->input($field, [])));
        }

        return $filters;
    }
}
