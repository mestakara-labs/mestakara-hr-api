<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Mobile\AreaCheck;
use App\Services\Mobile\AttendanceHistory;
use App\Services\Mobile\AttendanceIntake;
use App\Services\Mobile\MobileCapabilities;
use App\Services\Mobile\SubordinateDirectory;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Absen di aplikasi mobile (mock_attendance.dart, mock_proxy.dart, mock_schedule.dart).
 *
 *   GET  /mobile/today                                 shift & absen hari ini, rekap bulan, absen terakhir
 *   GET  /mobile/work-locations                        lokasi aktif regu karyawan [{id, name, latitude, longitude, radius_m}]
 *   POST /mobile/attendance-events                     { events: [...] } → jawaban per absen
 *   GET  /mobile/attendance-history?month=YYYY-MM      rekap + daftar harian
 *   GET  /mobile/attendance-history/{date}             detail satu hari
 *   GET  /mobile/schedules?from=&to=                   jadwal + regu + hari libur
 *   GET  /mobile/subordinates?filter=&search=&page=    bawahan Casual (can_clock_for_subordinates)
 *   POST /mobile/subordinate-attendance-events         { events: [...] } → jawaban per bawahan
 *   GET  /mobile/subordinate-attendance-events?date=   absen yang dicatat akun ini
 */
class MobileAttendanceController extends Controller
{
    /**
     * Beranda hari ini
     */
    public function today(Request $request, AttendanceHistory $history): JsonResponse
    {
        return MobileResponse::ok($history->today($this->user($request)->employee));
    }

    /**
     * Lokasi kerja
     *
     * Lokasi AKTIF semua regu tempat karyawan menjadi anggota hari ini (disimpan HP untuk cek area offline).
     */
    public function workLocations(Request $request, AreaCheck $area): JsonResponse
    {
        $locations = $area->locationsOf($this->user($request)->employee_id, LocalTime::today());

        return MobileResponse::ok($locations->map(fn ($location) => [
            'id' => $location->id,
            'name' => $location->name,
            'latitude' => $location->latitude,
            'longitude' => $location->longitude,
            'radius_m' => $location->radius_m,
        ])->values());
    }

    /**
     * Kirim absen sendiri
     *
     * Batch, idempoten per id. Kode tolak: already_recorded, period_locked, outside_window, no_schedule,
     * integrity_failed, not_allowed, invalid.
     */
    public function store(Request $request, AttendanceIntake $intake): JsonResponse
    {
        $request->validate(['events' => ['required', 'array', 'min:1', 'max:100']]);

        return MobileResponse::ok($intake->receiveSelf($this->user($request), $request->attributes->get('mobile_device'), array_values($request->input('events'))));
    }

    /**
     * Riwayat absen per bulan
     */
    public function history(Request $request, AttendanceHistory $history): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return MobileResponse::ok($history->month($this->user($request)->employee, $request->input('month') ?? LocalTime::today()->format('Y-m')));
    }

    /**
     * Detail absen satu hari
     */
    public function historyDay(Request $request, string $date, AttendanceHistory $history): JsonResponse
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new MobileException(422, 'Format tanggal harus yyyy-MM-dd.', 'validation_failed');
        }

        $day = $history->day($this->user($request)->employee, $date);
        if ($day === null) {
            throw new MobileException(404, 'Belum ada absen pada tanggal ini.', 'not_found');
        }

        return MobileResponse::ok($day);
    }

    /**
     * Jadwal shift
     *
     * Bawaan: bulan berjalan. Rentang maksimal 62 hari.
     */
    public function schedules(Request $request, AttendanceHistory $history): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = Carbon::parse($request->input('from') ?? LocalTime::today()->startOfMonth()->toDateString());
        $to = Carbon::parse($request->input('to') ?? $from->copy()->endOfMonth()->toDateString());
        if ($from->diffInDays($to) > 62) {
            throw new MobileException(422, 'Rentang jadwal maksimal 62 hari.', 'validation_failed');
        }

        return MobileResponse::ok($history->schedulePayload($this->user($request)->employee, $from->toDateString(), $to->toDateString()));
    }

    /**
     * Daftar bawahan
     */
    public function subordinates(Request $request, SubordinateDirectory $directory, MobileCapabilities $capabilities): JsonResponse
    {
        $request->validate([
            'filter' => ['nullable', 'in:not_clocked_in,not_clocked_out,all'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $this->user($request);
        $this->ensureSupervisor($user, $capabilities);
        $page = $directory->page($user, $request->input('filter') ?? 'all', (string) $request->input('search'), (int) ($request->input('page') ?? 1));

        return MobileResponse::ok($page['items'], $page['meta']);
    }

    /**
     * Absenkan bawahan
     *
     * Batch, jawaban per bawahan. Kode tolak: not_subordinate, already_recorded, period_locked, outside_window,
     * no_schedule, integrity_failed, invalid.
     */
    public function storeForSubordinates(Request $request, AttendanceIntake $intake): JsonResponse
    {
        $request->validate(['events' => ['required', 'array', 'min:1', 'max:500']]);

        return MobileResponse::ok($intake->receiveForSubordinates($this->user($request), $request->attributes->get('mobile_device'), array_values($request->input('events'))));
    }

    /**
     * Absen bawahan yang saya catat
     */
    public function recordedForSubordinates(Request $request, SubordinateDirectory $directory): JsonResponse
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        return MobileResponse::ok($directory->recordedBy($this->user($request), $request->input('date') ?? LocalTime::today()->toDateString()));
    }

    private function ensureSupervisor(User $user, MobileCapabilities $capabilities): void
    {
        if (! $capabilities->of($user->employee)['clock_subordinates']) {
            throw new MobileException(403, 'Anda tidak memiliki bawahan Casual.', 'not_supervisor');
        }
    }

    private function user(Request $request): User
    {
        return $request->user();
    }
}
