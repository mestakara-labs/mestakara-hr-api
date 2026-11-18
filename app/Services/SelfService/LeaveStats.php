<?php

namespace App\Services\SelfService;

use App\Enums\AttendanceCode;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\SelfServiceRequest;
use App\Models\WorkGroupMember;
use App\Services\Mobile\EmployeeContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * AKUMULASI IZIN & CUTI (bukan saldo: karyawan Casual tidak punya hak cuti, keputusan pemilik 18 Nov 2026) dan
 * KETERSEDIAAN TIM pada tanggal pengajuan.
 *
 * Akumulasi = pengajuan DISETUJUI (verifikasi Admin SDM) per jenis dalam satu tahun, menurut tanggal mulai.
 * pending_days = pengajuan izin/cuti sepanjang hari yang masih menunggu.
 */
class LeaveStats
{
    public function __construct(private EmployeeContext $context) {}

    /**
     * @param  list<string>  $employeeIds
     * @return array<string, array{leave_days: float, permit_days: float, permit_hours: float, pending_days: float, by_type: list<array{leave_type_id: string, name: string, days: float, hours: float}>}>
     */
    public function accumulation(array $employeeIds, int $year): array
    {
        $types = LeaveType::query()->ordered()->get()->keyBy('id');
        $requests = SelfServiceRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('type', [SelfServiceType::Permit->value, SelfServiceType::Leave->value])
            ->whereIn('status', [SelfServiceStatus::Approved->value, SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value])
            ->whereDateBetween('start_date', "{$year}-01-01", "{$year}-12-31")
            ->get()
            ->groupBy('employee_id');

        $result = [];
        foreach ($employeeIds as $employeeId) {
            $mine = $requests->get($employeeId, collect());
            $approved = $mine->where('status', SelfServiceStatus::Approved);
            $byType = $approved->groupBy('leave_type_id')
                ->map(fn (Collection $rows, string $typeId) => [
                    'leave_type_id' => $typeId,
                    'name' => $types->get($typeId)?->name ?? '-',
                    'days' => (float) $rows->sum('duration_days'),
                    'hours' => (float) $rows->sum('duration_hours'),
                    'sort' => $types->get($typeId)?->sort_order ?? 999,
                ])
                ->sortBy('sort')
                ->map(fn (array $row) => collect($row)->except('sort')->all())
                ->values()
                ->all();

            $result[$employeeId] = [
                'leave_days' => (float) $approved->where('type', SelfServiceType::Leave)->sum('duration_days'),
                'permit_days' => (float) $approved->where('type', SelfServiceType::Permit)->sum('duration_days'),
                'permit_hours' => (float) $approved->where('type', SelfServiceType::Permit)->sum('duration_hours'),
                'pending_days' => (float) $mine->filter(fn (SelfServiceRequest $request) => $request->status->isPending())->sum('duration_days'),
                'by_type' => $byType,
            ];
        }

        return $result;
    }

    /**
     * Ketersediaan regu pengaju pada setiap tanggal pengajuan: hadir = anggota − yang izin/cuti (pengajuan menunggu atau
     * disetujui, atau absensi berkode I/S/C/M). Pengaju sendiri dihitung tidak hadir.
     *
     * @return list<array{date: string, present: int, absent_names: list<string>, total: int, strength: int, tone: string}>
     */
    public function teamAvailability(SelfServiceRequest $request): array
    {
        $groupIds = $this->context->workGroups($request->employee_id, $request->start_date)->pluck('id');
        if ($groupIds->isEmpty()) {
            return [];
        }

        $from = $request->start_date->toDateString();
        $to = $request->end_date->toDateString();
        $members = WorkGroupMember::query()->with('employee:id,name')->whereIn('work_group_id', $groupIds)->get();
        $memberIds = $members->pluck('employee_id')->unique()->values()->all();

        $requests = SelfServiceRequest::query()
            ->whereIn('employee_id', $memberIds)
            ->whereIn('type', [SelfServiceType::Permit->value, SelfServiceType::Leave->value])
            ->where('all_day', true)
            ->whereIn('status', [SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value, SelfServiceStatus::Approved->value])
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->get();
        $absentDays = AttendanceDay::query()
            ->whereIn('employee_id', $memberIds)
            ->whereIn('status_code', [AttendanceCode::Permission->value, AttendanceCode::Sick->value, AttendanceCode::Leave->value, AttendanceCode::Absent->value])
            ->whereDateBetween('date', $from, $to)
            ->get(['employee_id', 'date']);
        $names = Employee::query()->whereKey($memberIds)->pluck('name', 'id');

        $days = [];
        for ($day = Carbon::parse($from); $day->lessThanOrEqualTo(Carbon::parse($to)); $day->addDay()) {
            $date = $day->toDateString();
            $active = $members->filter(fn (WorkGroupMember $member) => $member->isActiveOn($date))->pluck('employee_id')->unique();
            $absent = $active->filter(fn (string $id) => $requests->contains(fn (SelfServiceRequest $other) => $other->employee_id === $id
                    && $other->start_date->toDateString() <= $date && $other->end_date->toDateString() >= $date)
                || $absentDays->contains(fn (AttendanceDay $row) => $row->employee_id === $id && $row->date->toDateString() === $date)
                || $id === $request->employee_id);
            $total = $active->count();
            $present = $total - $absent->count();
            $strength = $total === 0 ? 0 : (int) round($present / $total * 100);

            $days[] = [
                'date' => $date,
                'present' => $present,
                'absent_names' => $absent->map(fn (string $id) => $names[$id] ?? '-')->sort()->values()->all(),
                'total' => $total,
                'strength' => $strength,
                'tone' => $strength >= 80 ? 'success' : ($strength >= 60 ? 'warning' : 'danger'),
            ];
        }

        return $days;
    }
}
