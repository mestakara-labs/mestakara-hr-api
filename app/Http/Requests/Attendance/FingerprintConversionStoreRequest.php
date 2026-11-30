<?php

namespace App\Http\Requests\Attendance;

/**
 * Unggah file mesin finger print (multipart/form-data): { file, period, employee_category, sub_unit_id?, replace_conversion_id? }.
 */
class FingerprintConversionStoreRequest extends AttendancePeriodRequest
{
    /** Sama dengan Unggah Absensi. */
    public const MAX_SIZE_MB = AttendanceImportRequest::MAX_SIZE_MB;

    protected bool $requiresCategory = true;

    protected bool $dailyWageOnly = true;

    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** File ekspor mesin "Daftar Catatan" (.xls, .xlsx, atau .csv), maks. 10 MB. */
            'file' => ['required', 'file', 'extensions:xls,xlsx,csv', 'max:'.(self::MAX_SIZE_MB * 1024)],
            /** Superadmin: batasi konversi ke karyawan yang ditempatkan di sub unit ini. Admin Sub Unit: diabaikan (sub unit akun). */
            'sub_unit_id' => ['nullable', 'uuid', 'exists:sub_units,id'],
            /** Draf yang diganti (langkah 1 "Ganti File"): dihapus setelah file baru terbaca. */
            'replace_conversion_id' => ['nullable', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'file.required' => 'File mesin finger print wajib diunggah',
            'file.file' => 'File mesin finger print wajib diunggah',
            'file.extensions' => 'Format file harus XLS, XLSX, atau CSV (ekspor laporan Daftar Catatan)',
            'file.max' => 'Ukuran file maksimal '.self::MAX_SIZE_MB.' MB',
            'sub_unit_id.exists' => 'Sub unit tidak ditemukan',
            'sub_unit_id.uuid' => 'Sub unit tidak ditemukan',
            'replace_conversion_id.uuid' => 'Draf yang diganti tidak ditemukan',
        ];
    }
}
