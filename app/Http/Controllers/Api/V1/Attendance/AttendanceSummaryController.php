<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\AttendanceSummaryRequest;
use App\Services\Attendance\AttendanceOverview;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Tab Daftar Hadir: ringkasan absensi per karyawan kategori itu (Casual / Daily Worker) yang aktif dalam periode.
 *
 *   GET /attendance-summaries?period=YYYY-MM&employee_category=casual|daily_worker|permanent_pkwt
 *   (Daily Worker: regular_overtime terisi, dw_overtime selalu 0. Tetap & PKWT tidak punya daftar hadir: dipakai
 *   sebagai pilihan karyawan Tambah Lembur; jumlah kode & blank_days 0, tanpa peringatan, hanya total lembur.)
 */
class AttendanceSummaryController extends Controller
{
    /**
     * Ringkasan daftar hadir
     *
     * Per karyawan: jumlah kode, hari aktif tanpa kode, total lembur reguler & DW, jumlah tanggal berreferensi (replaced_count), peringatan.
     */
    public function __invoke(AttendanceSummaryRequest $request, AttendanceOverview $overview): JsonResponse
    {
        return ApiResponse::success($overview->summaries($request->period(), $request->employeeCategory()), 'Ringkasan daftar hadir.');
    }
}
