<?php

namespace App\Http\Requests\Attendance;

use App\Enums\AttendanceReviewStatus;
use App\Enums\EmploymentStatus;
use App\Services\Attendance\AttendanceRecords;
use App\Support\SubUnitAccess;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query Rekap Daftar Hadir (GET /attendance-records, /summary, /export):
 *
 *   filter halaman  date_from, date_to (wajib, maks. 92 hari), sub_unit_id, work_group_id
 *   query umum      search, employment_status, division_id, sort, page, per_page
 *   judul kolom     position_title[], sub_unit_ids[], placement_object_name[], work_group_name[], placement_object_id[],
 *                   mode[], clock_in_note[], clock_out_note[], flags[], recorded_by[], review_status[]
 *                   (boleh satu nilai tanpa [], atau dipisah koma)
 */
class AttendanceRecordRequest extends FormRequest
{
    private const LIST_FIELDS = [
        'position_title', 'sub_unit_ids', 'placement_object_name', 'work_group_name', 'placement_object_id', 'mode', 'clock_in_note', 'clock_out_note', 'flags', 'recorded_by', 'review_status',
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
            /** @example 2026-11-01 */
            'date_from' => ['required', 'date_format:Y-m-d'],
            /** @example 2026-11-30 */
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from', function (string $attribute, mixed $value, Closure $fail) {
                if (strtotime((string) $value) - strtotime((string) $this->input('date_from')) > 92 * 86400) {
                    $fail('Rentang tanggal maksimal 92 hari');
                }
            }],
            'sub_unit_id' => ['nullable', 'string'],
            'work_group_id' => ['nullable', 'string'],
            'search' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', Rule::in(EmploymentStatus::values())],
            'division_id' => ['nullable', 'string'],
            'position_title' => ['nullable', 'array'],
            'position_title.*' => ['string', 'max:150'],
            'sub_unit_ids' => ['nullable', 'array'],
            'sub_unit_ids.*' => ['string'],
            'placement_object_name' => ['nullable', 'array'],
            'placement_object_name.*' => ['string', 'max:150'],
            'work_group_name' => ['nullable', 'array'],
            'work_group_name.*' => ['string', 'max:150'],
            'placement_object_id' => ['nullable', 'array'],
            'placement_object_id.*' => ['string'],
            'mode' => ['nullable', 'array'],
            'mode.*' => [Rule::in(['regular', 'field_duty'])],
            'clock_in_note' => ['nullable', 'array'],
            'clock_in_note.*' => [Rule::in(AttendanceRecords::NOTES)],
            'clock_out_note' => ['nullable', 'array'],
            'clock_out_note.*' => [Rule::in(AttendanceRecords::NOTES)],
            'flags' => ['nullable', 'array'],
            'flags.*' => [Rule::in(AttendanceRecords::FLAGS)],
            'recorded_by' => ['nullable', 'array'],
            'recorded_by.*' => [Rule::in(AttendanceRecords::RECORDERS)],
            'review_status' => ['nullable', 'array'],
            'review_status.*' => [Rule::in(AttendanceReviewStatus::values())],
            'sort' => ['nullable', Rule::in([...AttendanceRecords::SORTS, ...array_map(fn (string $sort) => "-{$sort}", AttendanceRecords::SORTS)])],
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
            'date_from' => $this->input('date_from'),
            'date_to' => $this->input('date_to'),
            'sub_unit_id' => $this->input('sub_unit_id') ?: null,
            'work_group_id' => $this->input('work_group_id') ?: null,
            'search' => trim((string) $this->input('search')) ?: null,
            'employment_status' => $this->input('employment_status'),
            'division_id' => $this->input('division_id') ?: null,
            'sort' => $this->input('sort') ?? '-date',
        ];
        foreach (self::LIST_FIELDS as $field) {
            $filters[$field] = array_values(array_unique((array) $this->input($field, [])));
        }

        return $filters;
    }

    /**
     * Hanya filter halaman (untuk ringkasan).
     *
     * @return array<string, mixed>
     */
    public function pageFilters(): array
    {
        return array_intersect_key($this->filters(), array_flip(['date_from', 'date_to', 'sub_unit_id', 'work_group_id']));
    }
}
