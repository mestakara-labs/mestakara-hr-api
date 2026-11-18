<?php

namespace App\Services\Mobile;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceEventType;
use App\Enums\AttendanceReviewStatus;
use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Models\AttendanceEvent;
use App\Models\Schedule;
use App\Services\Attendance\AttendanceDayService;

/**
 * REKAP HARIAN DARI ABSEN MOBILE (PRD 5 "Rekap harian"): attendance_days satu karyawan pada satu hari kerja dihitung
 * ulang dari attendance_events setiap ada absen, termasuk yang datang terlambat (offline). Urutan memakai waktu
 * kejadian, bukan urutan diterima. Ditulis lewat AttendanceDayService (sumber mobile / supervisor; koreksi manual menang).
 *
 * Absen yang TIDAK dihitung: ditolak (periode dikunci), dinas luar yang belum diverifikasi, dan yang diarahkan ke koreksi.
 */
class DailyRecap
{
    public function __construct(private AttendanceDayService $days) {}

    public function recompute(string $employeeId, string $workDate): ?AttendanceWriteOutcome
    {
        $events = AttendanceEvent::query()
            ->with('review')
            ->where('employee_id', $employeeId)
            ->whereDate('work_date', $workDate)
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->orderBy('occurred_at')
            ->get()
            ->reject(fn (AttendanceEvent $event) => in_array($event->review?->status, [
                AttendanceReviewStatus::AwaitingSupervisor, AttendanceReviewStatus::NeedsCorrection,
            ], true))
            ->values();

        if ($events->isEmpty()) {
            return null;
        }

        $clockIn = $events->first(fn (AttendanceEvent $event) => $event->event_type === AttendanceEventType::ClockIn);
        $clockOut = $events->last(fn (AttendanceEvent $event) => $event->event_type === AttendanceEventType::ClockOut);
        $scheduleId = $events->pluck('schedule_id')->filter()->first();
        $schedule = $scheduleId === null ? null : Schedule::query()->with('shift')->find($scheduleId);

        $values = [
            'status_code' => AttendanceCode::Work->value,
            'clock_in_at' => $clockIn?->occurred_at,
            'clock_out_at' => $clockOut?->occurred_at,
            'worked_minutes' => $clockIn !== null && $clockOut !== null && $clockOut->occurred_at->greaterThan($clockIn->occurred_at)
                ? (int) $clockIn->occurred_at->diffInMinutes($clockOut->occurred_at)
                : null,
            'late_minutes' => $schedule?->shift !== null && $clockIn !== null ? ShiftWindow::lateMinutes($schedule, $clockIn->occurred_at) : null,
            'early_leave_minutes' => $schedule?->shift !== null && $clockOut !== null ? ShiftWindow::earlyLeaveMinutes($schedule, $clockOut->occurred_at) : null,
            'schedule_id' => $scheduleId,
        ];

        $bySupervisorOnly = $events->every(fn (AttendanceEvent $event) => $event->recorded_by !== null);

        return $this->days->write($employeeId, $workDate, $values, $bySupervisorOnly ? AttendanceSource::Supervisor : AttendanceSource::Mobile);
    }
}
