<?php

namespace App\Http\Requests\Attendance;

use App\Support\LocalTime;
use App\Support\UploadRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /manual-attendances (multipart). Dua bentuk:
 *
 *   per karyawan  mode=employee, employee_id, date, clock_type (in_out|in_only|out_only), clock_in, clock_out,
 *                 location_mode (work_location|field_duty), location_id (wajib untuk work_location),
 *                 field_duty_place (wajib untuk field_duty), reason (wajib, 5–500 karakter), note?, attachment? (jpg/png/pdf ≤ 2 MB)
 *   per regu      mode=work_group, work_group_id, date, location_id, reason, note?,
 *                 entries[i][employee_id], entries[i][clock_in], entries[i][clock_out] (salah satu boleh kosong)
 *
 * Jam "HH:MM" (jam dinding unit). Tanggal di masa depan ditolak.
 */
class ManualAttendanceRequest extends FormRequest
{
    public function rules(): array
    {
        $employeeMode = $this->input('mode') === 'employee';

        return [
            'mode' => ['required', Rule::in(['employee', 'work_group'])],
            /** @example 2026-11-03 */
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.LocalTime::today()->toDateString()],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'note' => ['nullable', 'string', 'max:1000'],
            'attachment' => ['nullable', 'file', function (string $attribute, mixed $file, Closure $fail) {
                $error = (new UploadRule('Lampiran', ['jpg', 'jpeg', 'png', 'pdf'], 2))->check($file);
                if ($error !== null) {
                    $fail($error);
                }
            }],

            'employee_id' => [Rule::requiredIf($employeeMode), 'nullable', 'string', 'exists:employees,id'],
            'clock_type' => [Rule::requiredIf($employeeMode), 'nullable', Rule::in(['in_out', 'in_only', 'out_only'])],
            'clock_in' => [Rule::requiredIf($employeeMode && in_array($this->input('clock_type'), ['in_out', 'in_only'], true)), 'nullable', 'date_format:H:i'],
            'clock_out' => [Rule::requiredIf($employeeMode && in_array($this->input('clock_type'), ['in_out', 'out_only'], true)), 'nullable', 'date_format:H:i'],
            'location_mode' => [Rule::requiredIf($employeeMode), 'nullable', Rule::in(['work_location', 'field_duty'])],
            'location_id' => [
                Rule::requiredIf(! $employeeMode || $this->input('location_mode') === 'work_location'),
                'nullable', 'string', 'exists:attendance_locations,id',
            ],
            'field_duty_place' => [Rule::requiredIf($employeeMode && $this->input('location_mode') === 'field_duty'), 'nullable', 'string', 'max:255'],

            'work_group_id' => [Rule::requiredIf(! $employeeMode), 'nullable', 'string', 'exists:work_groups,id'],
            'entries' => [Rule::requiredIf(! $employeeMode), 'nullable', 'array', 'max:500'],
            'entries.*.employee_id' => ['required', 'string', 'exists:employees,id'],
            'entries.*.clock_in' => ['nullable', 'date_format:H:i'],
            'entries.*.clock_out' => ['nullable', 'date_format:H:i'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.before_or_equal' => 'Tanggal tidak boleh di masa depan',
            'reason.required' => 'Alasan wajib diisi',
            'reason.min' => 'Alasan minimal 5 karakter',
            'location_id.required' => 'Lokasi absen wajib dipilih',
            'field_duty_place.required' => 'Tempat dinas luar wajib diisi',
            'clock_in.required' => 'Jam masuk wajib diisi',
            'clock_out.required' => 'Jam pulang wajib diisi',
        ];
    }

    /** @return array{mode: string, date: string, work_group_id: ?string, location_mode: string, location_id: ?string, field_duty_place: ?string, reason: string, note: ?string} */
    public function common(): array
    {
        $employeeMode = $this->input('mode') === 'employee';

        return [
            'mode' => $this->input('mode'),
            'date' => $this->input('date'),
            'work_group_id' => $employeeMode ? null : $this->input('work_group_id'),
            'location_mode' => $employeeMode ? $this->input('location_mode') : 'work_location',
            'location_id' => $this->input('location_id') ?: null,
            'field_duty_place' => $this->input('field_duty_place') ?: null,
            'reason' => trim((string) $this->input('reason')),
            'note' => $this->input('note') ?: null,
        ];
    }

    /** @return list<array{employee_id: string, clock_type: string, clock_in: ?string, clock_out: ?string}> */
    public function entries(): array
    {
        if ($this->input('mode') === 'employee') {
            $type = $this->input('clock_type');

            return [[
                'employee_id' => $this->input('employee_id'),
                'clock_type' => $type,
                'clock_in' => $type === 'out_only' ? null : $this->input('clock_in'),
                'clock_out' => $type === 'in_only' ? null : $this->input('clock_out'),
            ]];
        }

        return collect((array) $this->input('entries', []))
            ->unique('employee_id')
            ->map(fn (array $entry) => [
                'employee_id' => $entry['employee_id'],
                'clock_type' => match (true) {
                    filled($entry['clock_in'] ?? null) && filled($entry['clock_out'] ?? null) => 'in_out',
                    filled($entry['clock_in'] ?? null) => 'in_only',
                    default => 'out_only',
                },
                'clock_in' => ($entry['clock_in'] ?? null) ?: null,
                'clock_out' => ($entry['clock_out'] ?? null) ?: null,
            ])
            ->values()
            ->all();
    }
}
