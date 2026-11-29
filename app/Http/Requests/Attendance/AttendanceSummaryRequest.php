<?php

namespace App\Http\Requests\Attendance;

/**
 * Ringkasan daftar hadir: ?period=YYYY-MM&employee_category=casual|daily_worker|permanent_pkwt
 * (Tetap & PKWT tidak punya daftar hadir: dipakai sebagai pilihan karyawan Tambah Lembur, jumlah kode selalu 0).
 */
class AttendanceSummaryRequest extends AttendancePeriodRequest
{
    protected bool $requiresCategory = true;
}
