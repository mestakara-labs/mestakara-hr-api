<?php

namespace App\Services\Dashboard;

use App\Enums\Ability;
use App\Enums\AttendanceReviewStatus;
use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Enums\Mood;
use App\Enums\SelfServiceStatus;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\Employee;
use App\Models\SelfServiceRequest;
use App\Models\User;
use App\Support\LocalTime;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Blok APLIKASI MOBILE di dashboard (Bagian E), bulan berjalan, ikut cakupan sub unit akun:
 *
 *   events_this_month        absen mobile diterima bulan ini
 *   casual_employees         karyawan Casual aktif
 *   self_clock_rate          % absen bulan ini yang dicatat karyawan sendiri (sisanya oleh atasan)
 *   flagged_unreviewed       absen bertanda yang belum ditinjau (pending / menunggu atasan)
 *   casual_without_account   karyawan Casual aktif yang belum punya akun
 *   pending_verifications    pengajuan menunggu verifikasi Admin SDM (hanya pengajuan.verifikasi, selain itu null)
 *   mood_distribution        jumlah mood bulan ini (hanya mood.lihat, selain itu null)
 */
class MobileDashboard
{
    public function __construct(private SubUnitAccess $access) {}

    public function summary(User $user): array
    {
        $today = LocalTime::today();
        [$from, $to] = [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString()];
        $events = fn () => $this->scopeEvents(AttendanceEvent::query()->where('status', AttendanceEvent::STATUS_ACCEPTED)->whereDateBetween('work_date', $from, $to));
        $total = $events()->count();
        $self = $events()->whereNull('recorded_by')->count();
        $casuals = fn () => $this->access->scopeEmployees(Employee::query())
            ->where('employment_status', EmploymentStatus::Casual->value)
            ->where('active_status', EmployeeActiveStatus::Active->value);

        return [
            'month' => $today->format('Y-m'),
            'events_this_month' => $total,
            'casual_employees' => $casuals()->count(),
            'self_clock_rate' => $total === 0 ? 0.0 : round($self / $total * 100, 1),
            'flagged_unreviewed' => AttendanceEventReview::query()
                ->whereIn('status', [AttendanceReviewStatus::Pending->value, AttendanceReviewStatus::AwaitingSupervisor->value])
                ->whereIn('attendance_event_id', $this->scopeEvents(AttendanceEvent::query())->select('id'))
                ->count(),
            'casual_without_account' => $casuals()->whereDoesntHave('user')->count(),
            'pending_verifications' => $user->hasAbility(Ability::SelfServiceVerify)
                ? SelfServiceRequest::query()->where('status', SelfServiceStatus::PendingHr)->count()
                : null,
            'mood_distribution' => $user->hasAbility(Ability::WellbeingView)
                ? collect(Mood::values())->mapWithKeys(fn (string $mood) => [$mood => $events()->whereNull('recorded_by')->where('mood', $mood)->count()])->all()
                : null,
        ];
    }

    /**
     * Absen yang terlihat akun: Admin Sub Unit = karyawan yang bertugas di sub unitnya pada tanggal absen.
     *
     * @param  Builder<AttendanceEvent>  $query
     * @return Builder<AttendanceEvent>
     */
    private function scopeEvents(Builder $query): Builder
    {
        if (! $this->access->isLimited()) {
            return $query;
        }

        return $query->whereExists(fn (QueryBuilder $assignment) => $assignment->select(DB::raw(1))
            ->from('position_assignments')
            ->whereColumn('position_assignments.employee_id', 'attendance_events.employee_id')
            ->where('position_assignments.sub_unit_id', $this->access->subUnitId)
            ->whereColumn('position_assignments.start_date', '<=', 'attendance_events.work_date')
            ->where(fn (QueryBuilder $end) => $end->whereNull('position_assignments.end_date')
                ->orWhereColumn('position_assignments.end_date', '>=', 'attendance_events.work_date')));
    }
}
