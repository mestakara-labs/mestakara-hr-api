<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\MachineIdEmployeeOptionsRequest;
use App\Http\Requests\Attendance\MachineIdMappingBulkRequest;
use App\Http\Requests\Attendance\MachineIdMappingIndexRequest;
use App\Http\Requests\Attendance\MachineIdMappingUpdateRequest;
use App\Models\FingerprintConversion;
use App\Models\MachineIdMapping;
use App\Services\Attendance\Fingerprint\FingerprintConversionService;
use App\Services\Attendance\Fingerprint\MachineIdMappingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * PEMETAAN ID MESIN finger print -> karyawan (can:absensi.kelola). Perubahan hanya berlaku untuk konversi berikutnya.
 *
 *   GET    /machine-id-mappings                    daftar (manual / otomatis / semua)
 *   GET    /machine-id-mappings/employee-options   pilihan karyawan (tab Pemetaan)
 *   POST   /machine-id-mappings/bulk               simpan hasil konfirmasi langkah Pencocokan
 *   PUT    /machine-id-mappings/{id}               ubah karyawan / abaikan
 *   DELETE /machine-id-mappings/{id}               lepas pasangan ("Pakai Lagi" untuk ID yang diabaikan)
 *   GET    /machine-id-mappings/{id}/history       riwayat
 */
class MachineIdMappingController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private MachineIdMappingService $mappings) {}

    /**
     * Daftar pemetaan ID mesin
     *
     * Baris otomatis (cocok No. Registrasi, tidak disimpan) ber-`id` null.
     */
    public function index(MachineIdMappingIndexRequest $request): JsonResponse
    {
        return ApiResponse::success($this->mappings->list(
            $request->validated('filter') ?? 'all',
            $request->validated('search'),
            (int) $request->validated('page', 1),
            (int) $request->validated('per_page', self::PER_PAGE),
        ), 'Pemetaan ID mesin.');
    }

    /**
     * Pilihan karyawan
     *
     * Karyawan aktif (Casual & Daily Worker) dalam cakupan akun, urut kemiripan dengan nama di mesin (0–100).
     */
    public function employeeOptions(MachineIdEmployeeOptionsRequest $request): JsonResponse
    {
        return ApiResponse::success(
            $this->mappings->employeeOptions($request->validated('machine_name'), $request->validated('search')),
            'Pilihan karyawan.',
        );
    }

    /**
     * Simpan pasangan hasil konfirmasi
     */
    public function bulk(MachineIdMappingBulkRequest $request, FingerprintConversionService $conversions): JsonResponse
    {
        $conversion = FingerprintConversion::query()->findOrFail($request->validated('conversion_id'));
        $conversions->ensureAccessible($conversion);

        $saved = $this->mappings->saveBulk($conversion, $request->validated('items'));

        return ApiResponse::success(
            array_map(fn (MachineIdMapping $mapping) => $this->mappings->manualItem($mapping->load(['employee.assignments.position', 'employee.assignments.subUnit', 'creator', 'originConversion'])), $saved),
            'Pemetaan ID mesin berhasil disimpan.',
        );
    }

    /**
     * Ubah pasangan
     */
    public function update(MachineIdMappingUpdateRequest $request, MachineIdMapping $mapping): JsonResponse
    {
        $mapping = $this->mappings->update($mapping, $request->validated('employee_id'), $request->matchMethod());

        return ApiResponse::success(
            $this->mappings->manualItem($mapping->load(['employee.assignments.position', 'employee.assignments.subUnit', 'creator', 'originConversion'])),
            'Pemetaan ID mesin berhasil diubah.',
        );
    }

    /**
     * Lepas pasangan
     */
    public function destroy(MachineIdMapping $mapping): JsonResponse
    {
        $this->mappings->release($mapping);

        return ApiResponse::success(null, 'Pasangan ID mesin dilepas.');
    }

    /**
     * Riwayat pasangan
     */
    public function history(MachineIdMapping $mapping): JsonResponse
    {
        return ApiResponse::success($this->mappings->historyOf($mapping), 'Riwayat pemetaan ID mesin.');
    }
}
