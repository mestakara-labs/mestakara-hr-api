<?php

namespace App\Http\Requests\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filter daftar log audit:
 *   ?user_id=&entity_type=&action=&from=YYYY-MM-DD&to=YYYY-MM-DD&search=&page=1&per_page=25
 */
class AuditLogIndexRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    public function rules(): array
    {
        return [
            /** Akun pelaku. */
            'user_id' => ['nullable', 'string'],
            /** Jenis data, mis. karyawan, jabatan, mutasi (lihat App\Enums\AuditEntity). */
            'entity_type' => ['nullable', Rule::enum(AuditEntity::class)],
            /** dibuat / diubah / dihapus / dikunci / dibuka / login / diunggah. */
            'action' => ['nullable', Rule::enum(AuditAction::class)],
            /** @example 2026-10-01 */
            'from' => ['nullable', 'date_format:Y-m-d'],
            /** @example 2026-10-31 */
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            /** Cari di nama pengguna & label data (mis. nama karyawan). */
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    public function messages(): array
    {
        return [
            'entity_type.enum' => 'Jenis data tidak dikenal',
            'action.enum' => 'Jenis kejadian tidak dikenal',
            'from.date_format' => 'Tanggal awal harus berformat YYYY-MM-DD',
            'to.date_format' => 'Tanggal akhir harus berformat YYYY-MM-DD',
            'to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal',
            'per_page.max' => 'Maksimal '.self::MAX_PER_PAGE.' baris per halaman',
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
