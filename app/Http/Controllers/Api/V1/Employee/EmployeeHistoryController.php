<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Enums\Ability;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\Attendance\AttendanceRecords;
use App\Services\Attendance\AttendanceRecordSheet;
use App\Services\Attendance\EmployeeAttendanceHistory;
use App\Services\Payroll\EmployeePayrollHistory;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\TableWorkbook;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * RIWAYAT ABSENSI & UPAH PER KARYAWAN (desain v2 Bagian F): Detail Absensi Karyawan, Detail Upah Karyawan, tab
 * Histori Absensi / Histori Upah di detail Data Karyawan.
 *
 *   GET /employees/{id}/attendance-calendar?month=YYYY-MM                 (rekap-hadir.lihat)
 *   GET /employees/{id}/attendance-records?date_from=&date_to=            (rekap-hadir.lihat)
 *   GET /employees/{id}/attendance-records/export?date_from=&date_to=     (rekap-hadir.lihat; Excel kolom Rekap Daftar Hadir)
 *   GET /employees/{id}/attendance-records/{date}                         (rekap-hadir.lihat)
 *   GET /employees/{id}/payroll-history?month_from=YYYY-MM&month_to=YYYY-MM   (karyawan.lihat; angka: upah.kelola)
 *   GET /employees/{id}/payroll-history/export?month_from=&month_to=&format=xlsx   (karyawan.lihat + upah.kelola)
 *   GET /employees/{id}/payroll-history/trend?year=2026
 *   GET /employees/{id}/payroll-history/{period}
 *
 * Admin Sub Unit: hanya karyawan sub unitnya (middleware sub-unit).
 */
class EmployeeHistoryController extends Controller
{
    /**
     * Kalender absensi satu bulan
     */
    public function calendar(Request $request, Employee $employee, EmployeeAttendanceHistory $history): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return ApiResponse::success(
            $history->calendar($employee, $request->input('month') ?? LocalTime::today()->format('Y-m')),
            'Kalender absensi karyawan.',
        );
    }

    /**
     * Daftar absensi per tanggal
     */
    public function records(Request $request, Employee $employee, EmployeeAttendanceHistory $history): JsonResponse
    {
        $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from', $this->maxDays(92)],
        ]);

        return ApiResponse::success(
            $history->records($employee, $request->input('date_from'), $request->input('date_to')),
            'Riwayat absensi karyawan.',
        );
    }

    /**
     * Ekspor Daftar Kehadiran satu karyawan (Excel)
     *
     * Kolom sama dengan ekspor Rekap Daftar Hadir; maks. 92 hari. Nama file di header Content-Disposition.
     */
    public function exportRecords(Request $request, Employee $employee, AttendanceRecords $records): BinaryFileResponse
    {
        $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from', $this->maxDays(92)],
        ]);
        $from = Carbon::parse($request->input('date_from'));
        $to = Carbon::parse($request->input('date_to'));
        $rows = $records->query(['date_from' => $from->toDateString(), 'date_to' => $to->toDateString(), 'employee_id' => $employee->id, 'sort' => 'date'])->get();
        $items = array_map(AttendanceRecordSheet::row(...), $records->hydrate($rows));

        return TableWorkbook::download(
            "Daftar Kehadiran {$employee->name} {$from->format('Y-m-d')} sd {$to->format('Y-m-d')}.xlsx",
            'Daftar Kehadiran',
            "{$employee->name} - periode {$from->format('d-m-Y')} s.d. {$to->format('d-m-Y')}",
            AttendanceRecordSheet::HEADERS,
            $items,
        );
    }

    /**
     * Detail absen satu tanggal
     *
     * 404 bila tidak ada absen pada tanggal itu. Isi curhat tidak ikut.
     */
    public function day(Employee $employee, string $date, EmployeeAttendanceHistory $history): JsonResponse
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 404);
        $detail = $history->day($employee, $date);
        abort_if($detail === null, 404, 'Tidak ada absen pada tanggal ini.');

        return ApiResponse::success($detail, 'Detail absen.');
    }

    /**
     * Riwayat upah per bulan
     *
     * Maks. 24 bulan. Bulan belum dikunci = draft (dihitung sekarang). Angka null tanpa upah.kelola.
     */
    public function payroll(Request $request, Employee $employee, EmployeePayrollHistory $history): JsonResponse
    {
        $request->validate([
            'month_from' => ['nullable', 'date_format:Y-m'],
            'month_to' => ['nullable', 'date_format:Y-m', 'after_or_equal:month_from'],
        ]);
        $to = $request->input('month_to') ?? LocalTime::today()->format('Y-m');
        $from = $request->input('month_from') ?? Carbon::createFromFormat('Y-m-d', "{$to}-01")->subMonths(11)->format('Y-m');

        return ApiResponse::success($history->history($employee, $from, $to, $this->withPay($request)), 'Riwayat upah karyawan.');
    }

    /**
     * Ekspor riwayat upah (Excel)
     *
     * Tabel per bulan seperti layar Detail Upah Karyawan + baris total. Maks. 24 bulan.
     */
    public function payrollExport(Request $request, Employee $employee, EmployeePayrollHistory $history): BinaryFileResponse
    {
        $request->validate([
            'month_from' => ['nullable', 'date_format:Y-m'],
            'month_to' => ['nullable', 'date_format:Y-m', 'after_or_equal:month_from'],
            'format' => ['nullable', 'in:xlsx'],
        ]);
        $to = $request->input('month_to') ?? LocalTime::today()->format('Y-m');
        $from = $request->input('month_from') ?? Carbon::createFromFormat('Y-m-d', "{$to}-01")->subMonths(11)->format('Y-m');
        $table = $history->table($employee, $from, $to);

        return TableWorkbook::download(
            "Riwayat Upah {$employee->name} {$from} sd {$to}.xlsx",
            'Riwayat Upah Karyawan',
            "{$employee->name} - periode {$from} s.d. {$to}",
            $table['headers'],
            $table['rows'],
        );
    }

    /**
     * Tren upah bersih setahun
     */
    public function trend(Request $request, Employee $employee, EmployeePayrollHistory $history): JsonResponse
    {
        $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);

        return ApiResponse::success(
            $history->trend($employee, (int) ($request->input('year') ?? LocalTime::today()->year), $this->withPay($request)),
            'Tren upah karyawan.',
        );
    }

    /**
     * Rincian upah satu periode
     */
    public function period(Request $request, Employee $employee, string $period, EmployeePayrollHistory $history): JsonResponse
    {
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $period) === 1, 404);
        $detail = $history->period($employee, $period, $this->withPay($request));
        abort_if($detail === null, 404, 'Karyawan tidak ada di Daftar Upah periode ini.');

        return ApiResponse::success($detail, 'Rincian upah karyawan.');
    }

    private function withPay(Request $request): bool
    {
        return $request->user()->hasAbility(Ability::PayrollManage);
    }

    private function maxDays(int $days): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($days) {
            if (strtotime((string) $value) - strtotime((string) request('date_from')) > $days * 86400) {
                $fail("Rentang tanggal maksimal {$days} hari");
            }
        };
    }
}
