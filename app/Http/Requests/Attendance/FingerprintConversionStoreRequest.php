<?php

namespace App\Http\Requests\Attendance;

use App\Enums\FingerprintEmployeeGroup;
use Illuminate\Validation\Rule;

/**
 * Unggah file mesin finger print (multipart/form-data): { file, period, employee_category, sub_unit_id?, replace_conversion_id? }.
 * employee_category = kelompok: casual | daily_worker | all (Casual + Daily Worker).
 */
class FingerprintConversionStoreRequest extends AttendancePeriodRequest
{
    /** Sama dengan Unggah Absensi. */
    public const MAX_SIZE_MB = AttendanceImportRequest::MAX_SIZE_MB;

    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** Kelompok: casual, daily_worker, atau all (Casual + Daily Worker). */
            'employee_category' => ['required', Rule::enum(FingerprintEmployeeGroup::class)],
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
            'employee_category.required' => FingerprintEmployeeGroup::INVALID_MESSAGE,
            'employee_category.enum' => FingerprintEmployeeGroup::INVALID_MESSAGE,
            'file.required' => 'File mesin finger print wajib diunggah',
            'file.file' => 'File mesin finger print wajib diunggah',
            'file.extensions' => 'Format file harus XLS, XLSX, atau CSV (ekspor laporan Daftar Catatan)',
            'file.max' => 'Ukuran file maksimal '.self::MAX_SIZE_MB.' MB',
            'sub_unit_id.exists' => 'Sub unit tidak ditemukan',
            'sub_unit_id.uuid' => 'Sub unit tidak ditemukan',
            'replace_conversion_id.uuid' => 'Draf yang diganti tidak ditemukan',
        ];
    }

    public function group(): FingerprintEmployeeGroup
    {
        return FingerprintEmployeeGroup::from($this->validated('employee_category'));
    }
}
