<?php

namespace App\Services\Mobile;

use App\Enums\AttendanceEventType;
use App\Models\Holiday;
use App\Models\Schedule;
use App\Models\Shift;
use Illuminate\Support\Carbon;

/**
 * JENDELA ABSEN dari jadwal & pengaturan shift (PRD 5 "Jendela absen", PROXY-13). Berlaku untuk absen sendiri dan
 * absen oleh atasan:
 *
 *   absen masuk   dari (mulai shift − checkin_window_before_minutes) sampai selesai shift.
 *                 Lewat (mulai + late_tolerance_minutes) = terlambat; terlambat dihitung dari jam mulai shift.
 *   absen pulang  dari mulai shift sampai (selesai shift + checkout_window_after_minutes). Sebelum selesai = pulang cepat.
 *
 * Hari kerja (work_date) = tanggal jadwal, jadi shift malam yang lewat tengah malam tetap milik tanggal mulainya.
 * Semua jam = jam dinding unit (LocalTime).
 */
class ShiftWindow
{
    /**
     * Cari jadwal yang jendela absennya memuat waktu itu (jadwal tanggal itu atau sehari sebelumnya, untuk shift malam).
     *
     * @return array{schedule: ?Schedule, code: ?string} code: null (cocok) | no_schedule | outside_window
     */
    public function match(string $employeeId, AttendanceEventType $type, Carbon $at): array
    {
        $schedules = Schedule::query()
            ->with('shift')
            ->where('employee_id', $employeeId)
            ->whereNotNull('shift_id')
            ->whereDateBetween('work_date', $at->copy()->subDay()->toDateString(), $at->toDateString())
            ->orderByDesc('work_date')
            ->get();

        if ($schedules->isEmpty()) {
            return ['schedule' => null, 'code' => 'no_schedule'];
        }

        foreach ($schedules as $schedule) {
            [$open, $close] = self::window($schedule, $type);
            if ($at->betweenIncluded($open, $close)) {
                return ['schedule' => $schedule, 'code' => null];
            }
        }

        $today = $schedules->first(fn (Schedule $schedule) => $schedule->work_date->toDateString() === $at->toDateString());

        return ['schedule' => null, 'code' => $today === null ? 'no_schedule' : 'outside_window'];
    }

    /**
     * Jendela [buka, tutup] absen jenis itu untuk satu jadwal.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function window(Schedule $schedule, AttendanceEventType $type): array
    {
        $shift = $schedule->shift;
        $start = $schedule->planned_start->copy();
        $end = $schedule->planned_end->copy();

        return $type === AttendanceEventType::ClockIn
            ? [$start->copy()->subMinutes($shift->checkin_window_before_minutes), $end]
            : [$start, $end->copy()->addMinutes($shift->checkout_window_after_minutes)];
    }

    /** Menit terlambat (0 bila masih dalam toleransi). */
    public static function lateMinutes(Schedule $schedule, Carbon $clockIn): int
    {
        $grace = $schedule->planned_start->copy()->addMinutes($schedule->shift->late_tolerance_minutes);

        return $clockIn->greaterThan($grace) ? (int) $schedule->planned_start->diffInMinutes($clockIn) : 0;
    }

    /** Menit pulang lebih cepat dari selesai shift. */
    public static function earlyLeaveMinutes(Schedule $schedule, Carbon $clockOut): int
    {
        return $clockOut->lessThan($schedule->planned_end) ? (int) $clockOut->diffInMinutes($schedule->planned_end) : 0;
    }

    /** Label hasil absen untuk HP, mis. "Tepat waktu", "Terlambat 14 mnt", "Pulang cepat 5 mnt", "Sesuai jadwal". */
    public static function label(?Schedule $schedule, AttendanceEventType $type, Carbon $at): ?string
    {
        if ($schedule === null) {
            return null;
        }

        if ($type === AttendanceEventType::ClockIn) {
            $late = self::lateMinutes($schedule, $at);

            return $late > 0 ? "Terlambat {$late} mnt" : 'Tepat waktu';
        }

        $early = self::earlyLeaveMinutes($schedule, $at);

        return $early > 0 ? "Pulang cepat {$early} mnt" : 'Sesuai jadwal';
    }

    /**
     * Satu hari jadwal dalam bentuk API mobile (mock_schedule.dart mockScheduleFor()).
     *
     * @return array<string, mixed>
     */
    public static function dayPayload(string $date, ?Schedule $schedule, ?Holiday $holiday = null): array
    {
        $shift = $schedule?->shift;
        if ($schedule === null || $shift === null) {
            return [
                'date' => $date,
                'shift_code' => $schedule === null ? null : 'L',
                'shift_name' => $schedule === null ? 'Tanpa jadwal' : 'Libur',
                'is_off' => true,
                'holiday_name' => $holiday?->name,
            ];
        }

        [$inOpen, $inClose] = self::window($schedule, AttendanceEventType::ClockIn);
        [, $outClose] = self::window($schedule, AttendanceEventType::ClockOut);

        return [
            'date' => $date,
            'schedule_id' => $schedule->id,
            'shift_code' => $shift->code,
            'shift_name' => $shift->name,
            'start_time' => $schedule->planned_start->format('H:i'),
            'end_time' => $schedule->planned_end->format('H:i'),
            'checkin_open' => $inOpen->format('H:i'),
            // Batas jendela absen masuk yang SEBENARNYA (selesai shift; setelah toleransi = terlambat).
            'checkin_close' => $inClose->format('H:i'),
            // Batas tepat waktu: lewat dari ini dihitung terlambat.
            'on_time_until' => $schedule->planned_start->copy()->addMinutes($shift->late_tolerance_minutes)->format('H:i'),
            'checkout_open' => $schedule->planned_end->format('H:i'),
            'checkout_close' => $outClose->format('H:i'),
            'late_tolerance_minutes' => $shift->late_tolerance_minutes,
            'crosses_midnight' => $shift->crossesMidnight(),
            'is_off' => false,
            'holiday_name' => $holiday?->name,
        ];
    }
}
