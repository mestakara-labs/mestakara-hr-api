<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\AttendancePeriodRequest;
use App\Http\Requests\Attendance\EmployeeAttendanceRequest;
use App\Models\Employee;
use App\Services\Attendance\AttendanceDayService;
use App\Services\Attendance\AttendanceEmployees;
use App\Services\Attendance\AttendanceOverview;
use App\Services\Attendance\AttendancePeriod;
use App\Support\ApiResponse;
use App\Support\SubUnitAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Absensi SATU karyawan.
 *
 *   GET /employees/{id}/attendance?period=YYYY-MM   setiap tanggal periode dan lembur (data terakhir, tanpa riwayat)
 *   PUT /employees/{id}/attendance                   KOREKSI MANUAL satu tanggal { date, status_code|null }
 *
 * Admin Sub Unit: hanya tanggal ketika karyawan bertugas di sub unitnya (403 untuk tanggal / karyawan lain).
 *
 * Data terakhir yang berlaku dari sumber apa pun: koreksi manual mengganti isi tanggal itu, dan unggahan / mobile / finger
 * print sesudahnya juga mengganti koreksi manual. Isi yang diganti sumber lain tampil di days[].references.
 */
class EmployeeAttendanceController extends Controller
{
    /**
     * Detail absensi karyawan
     */
    public function show(AttendancePeriodRequest $request, Employee $employee, AttendanceOverview $overview, SubUnitAccess $access): JsonResponse
    {
        $period = $request->period();
        if (! $access->scopeEmployeesBetween(Employee::query()->whereKey($employee->id), $period->start(), $period->end())->exists()) {
            SubUnitAccess::deny();
        }

        return ApiResponse::success($overview->employeeDetail($employee, $period), 'Detail absensi karyawan.');
    }

    /**
     * Koreksi manual absensi
     *
     * `status_code: null` = kosongkan tanggal itu. Ditolak 422 kalau karyawan bukan Casual/DW, tidak aktif pada
     * tanggal itu, atau periode upahnya dikunci; 403 kalau Admin Sub Unit & tanggal itu bukan milik sub unitnya.
     */
    public function update(
        EmployeeAttendanceRequest $request,
        Employee $employee,
        AttendanceDayService $dayService,
        AttendanceEmployees $attendanceEmployees,
        AttendanceOverview $overview,
        SubUnitAccess $access,
    ): JsonResponse {
        $date = $request->validated('date');
        $access->ensureEmployeeOn($employee, $date);
        $period = new AttendancePeriod(substr($date, 0, 7));
        $period->ensureNotLocked();

        if (! $attendanceEmployees->one($employee, $period)->isActiveOn($date)) {
            throw ValidationException::withMessages(['date' => 'Karyawan tidak aktif pada tanggal '.Carbon::parse($date)->format('d/m/Y')]);
        }

        $code = $request->validated('status_code');
        $outcome = $code === null
            ? $dayService->clear($employee->id, $date, AttendanceSource::Manual)
            : $dayService->write($employee->id, $date, ['status_code' => $code], AttendanceSource::Manual);

        $message = match ($outcome) {
            AttendanceWriteOutcome::Unchanged => 'Tidak ada perubahan.',
            AttendanceWriteOutcome::Deleted => 'Absensi tanggal itu berhasil dikosongkan.',
            default => 'Absensi berhasil dikoreksi.',
        };

        return ApiResponse::success([
            'outcome' => $outcome->value,
            ...$overview->employeeDetail($employee, $period),
        ], $message);
    }
}
