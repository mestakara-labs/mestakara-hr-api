<?php

namespace App\Services\SelfService;

use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use App\Enums\SelfServiceStatus;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Models\SelfServiceRequest;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Bentuk JSON lembur di aplikasi (desain mobile 28 Nov 2026): satu ITEM = satu kiriman (batch_id) berisi baris per
 * karyawan. Dokumen tetap satu per karyawan; batch hanya pengelompokan tampilan.
 *
 *   item  { batch_id, date, start_time, end_time, hours, description, type, source, status, stage, submitted_at,
 *           submitted_by, is_mine, includes_self, employee_count, for_label, supervisor, employees: [baris] }
 *   baris { request_id, number, employee_id, name, initials, position_title, is_self, status, stage, start_time, end_time,
 *           hours, approved_start_time, approved_end_time, approved_minutes, approved_hours, approved_description,
 *           is_adjusted, adjustment_reason, replaced_by_admin, reject_reason, note_for_employee, decided_at }
 *
 * replaced_by_admin = lembur yang disetujui sudah diganti data admin (unggah Excel / ubah manual): tidak dihitung lagi;
 * is_adjusted = true dan adjustment_reason = "Disesuaikan oleh admin".
 *
 * status item: pending (masih ada yang menunggu) | approved (semua disetujui) | rejected (semua ditolak) | partial.
 */
class OvertimeBatchPresenter
{
    public const RELATIONS = ['employee.assignments.position', 'submitter.assignments.position', 'supervisorDecider.employee', 'hrDecider', 'overtimeEntry'];

    /** Pesan untuk karyawan bila lembur yang disetujui diganti data admin (unggah / ubah manual). */
    public const REPLACED_BY_ADMIN_MESSAGE = 'Disesuaikan oleh admin';

    /**
     * Kelompokkan pengajuan per batch (data lama tanpa batch = satu item per pengajuan), urut tanggal terbaru.
     *
     * @param  iterable<SelfServiceRequest>  $requests
     * @return list<array<string, mixed>>
     */
    public function batches(iterable $requests, Employee $viewer): array
    {
        return collect($requests)
            ->groupBy(fn (SelfServiceRequest $request) => $request->batch_id ?? $request->id)
            ->map(fn (Collection $rows) => $this->batch($rows, $viewer))
            ->sortByDesc(fn (array $item) => $item['date'].' '.$item['submitted_at'])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, SelfServiceRequest>  $rows  pengajuan satu batch
     * @return array<string, mixed>
     */
    public function batch(Collection $rows, Employee $viewer): array
    {
        $rows = $rows->sortBy(fn (SelfServiceRequest $row) => ($row->employee_id === $row->submitterId() ? '0' : '1').$row->employee->name)->values();
        $first = $rows->first();
        $submitter = $first->submitter ?? $first->employee;
        $date = $first->start_date;
        $statuses = $rows->map(fn (SelfServiceRequest $row) => $row->status);
        $pending = $statuses->filter(fn (SelfServiceStatus $status) => $status->isPending());
        $includesSelf = $rows->contains(fn (SelfServiceRequest $row) => $row->employee_id === $viewer->id);
        $others = $rows->count() - ($includesSelf ? 1 : 0);
        $supervisorRow = $rows->first(fn (SelfServiceRequest $row) => $row->supervisor_decided_by !== null);

        return [
            'batch_id' => $first->batch_id ?? $first->id,
            'date' => $date->toDateString(),
            'start_time' => self::time($first->start_time),
            'end_time' => self::time($first->end_time),
            'hours' => $first->duration_hours,
            'description' => $first->reason,
            'type' => self::typeLabel($first->details['overtime_type'] ?? null),
            'source' => 'mobile',
            'status' => match (true) {
                $pending->isNotEmpty() => 'pending',
                $statuses->every(fn (SelfServiceStatus $status) => $status === SelfServiceStatus::Approved) => 'approved',
                $statuses->every(fn (SelfServiceStatus $status) => $status === SelfServiceStatus::Rejected) => 'rejected',
                default => 'partial',
            },
            'stage' => $pending->isEmpty() ? null : ($pending->contains(SelfServiceStatus::PendingSupervisor) ? SelfServiceStatus::PendingSupervisor->value : SelfServiceStatus::PendingHr->value),
            'submitted_at' => LocalTime::isoInstant($first->submitted_at),
            'submitted_by' => $this->person($submitter, $date),
            'is_mine' => $submitter?->id === $viewer->id,
            'includes_self' => $includesSelf,
            'employee_count' => $rows->count(),
            'for_label' => $includesSelf
                ? ($others === 0 ? 'Saya' : ($others === 1 ? 'Saya + '.$rows->firstWhere('employee_id', '!=', $viewer->id)->employee->name : "Saya + {$others} anggota"))
                : ($rows->count() === 1 ? $first->employee->name : $first->employee->name.' + '.($rows->count() - 1).' anggota'),
            'supervisor' => $supervisorRow === null ? null : [
                'name' => $supervisorRow->supervisorDecider?->employee?->name ?? $supervisorRow->supervisorDecider?->name,
                'decision' => $supervisorRow->supervisor_decision,
                'decided_at' => LocalTime::isoInstant($supervisorRow->supervisor_decided_at),
            ],
            'employees' => $rows->map(fn (SelfServiceRequest $row) => $this->row($row, $viewer))->all(),
        ];
    }

    /**
     * Lembur yang sudah tercatat tanpa pengajuan (diinput admin / rekomendasi sistem), bentuk sama dengan item batch.
     *
     * @return array<string, mixed>
     */
    public function entry(OvertimeEntry $entry, Employee $viewer): array
    {
        $hours = round($entry->duration_minutes / 60, 2);

        return [
            'batch_id' => null,
            'entry_id' => $entry->id,
            'date' => $entry->date->toDateString(),
            'start_time' => self::time($entry->start_time),
            'end_time' => self::time($entry->end_time),
            'hours' => $hours,
            'description' => $entry->description,
            'type' => self::typeLabel($entry->overtime_type?->value),
            'source' => $entry->source === OvertimeSource::SystemRecommendation ? 'system' : 'admin',
            'status' => 'approved',
            'stage' => null,
            'submitted_at' => null,
            'submitted_by' => null,
            'is_mine' => false,
            'includes_self' => true,
            'employee_count' => 1,
            'for_label' => 'Saya',
            'supervisor' => null,
            'employees' => [[
                'request_id' => null, 'number' => null, 'employee_id' => $viewer->id, 'name' => $viewer->name,
                'initials' => OvertimeSubmission::initials($viewer->name), 'position_title' => null, 'is_self' => true,
                'status' => 'approved', 'stage' => 'approved', 'start_time' => self::time($entry->start_time), 'end_time' => self::time($entry->end_time),
                'hours' => $hours, 'approved_start_time' => self::time($entry->start_time), 'approved_end_time' => self::time($entry->end_time),
                'approved_minutes' => $entry->duration_minutes, 'approved_hours' => $hours, 'approved_description' => null,
                'is_adjusted' => false, 'adjustment_reason' => null, 'replaced_by_admin' => false, 'reject_reason' => null, 'note_for_employee' => null, 'decided_at' => null,
            ]],
        ];
    }

    /** @return array<string, mixed> */
    public function row(SelfServiceRequest $row, Employee $viewer): array
    {
        $approved = $row->status === SelfServiceStatus::Approved;
        $replaced = $approved && $row->overtime_entry_id !== null && ($row->overtimeEntry?->isReplaced() ?? false);
        $approvedMinutes = $approved ? ($row->approved_minutes ?? (int) round($row->duration_hours * 60)) : null;

        return [
            'request_id' => $row->id,
            'number' => $row->number,
            'employee_id' => $row->employee_id,
            'name' => $row->employee->name,
            'initials' => OvertimeSubmission::initials($row->employee->name),
            'position_title' => $row->employee->mainAssignment($row->start_date)?->position?->title,
            'is_self' => $row->employee_id === $viewer->id,
            'status' => $row->status->forEmployee(),
            'stage' => $row->status->value,
            'start_time' => self::time($row->start_time),
            'end_time' => self::time($row->end_time),
            'hours' => $row->duration_hours,
            'approved_start_time' => $approved ? self::time($row->approved_start_time ?? $row->start_time) : null,
            'approved_end_time' => $approved ? self::time($row->approved_end_time ?? $row->end_time) : null,
            'approved_minutes' => $approvedMinutes,
            'approved_hours' => $approvedMinutes === null ? null : round($approvedMinutes / 60, 2),
            'approved_description' => $approved ? ($row->approved_description ?? $row->reason) : null,
            'is_adjusted' => $replaced || $row->adjusted_at !== null,
            'adjustment_reason' => $replaced ? self::REPLACED_BY_ADMIN_MESSAGE : $row->adjustment_reason,
            'replaced_by_admin' => $replaced,
            'reject_reason' => $row->status === SelfServiceStatus::Rejected ? ($row->reject_reason ?? $row->supervisor_reason) : null,
            'note_for_employee' => $row->note_for_employee,
            'decided_at' => LocalTime::isoInstant($row->hr_decided_at ?? $row->supervisor_decided_at),
        ];
    }

    /** @return array{employee_id: string, name: string, position_title: ?string}|null */
    public function person(?Employee $employee, Carbon $date): ?array
    {
        return $employee === null ? null : [
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'position_title' => $employee->mainAssignment($date)?->position?->title,
        ];
    }

    public static function typeLabel(?string $type): string
    {
        return $type === OvertimeType::DailyWorker->value ? 'Lembur DW' : 'Reguler';
    }

    public static function time(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 5);
    }
}
