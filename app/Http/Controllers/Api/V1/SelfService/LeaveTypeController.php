<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\AttendanceCode;
use App\Http\Controllers\Controller;
use App\Models\LeaveType;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * JENIS IZIN & CUTI (Bagian F1, layanan-mandiri.atur). Tanpa saldo / "potong saldo".
 *
 *   GET    /leave-types                    semua jenis (urut sort_order)
 *   POST   /leave-types                    { group, name, attendance_code, unit, attachment_rule, attachment_over_days?, is_active, sort_order? }
 *   PUT    /leave-types/{leave_type}
 *   DELETE /leave-types/{leave_type}       hanya bila belum pernah dipakai pengajuan (selain itu nonaktifkan)
 */
class LeaveTypeController extends Controller
{
    /**
     * Daftar jenis izin & cuti
     */
    public function index(): JsonResponse
    {
        return ApiResponse::success(
            LeaveType::query()->ordered()->withCount('requests')->get()->map(fn (LeaveType $type) => [...$type->payload(), 'requests_count' => $type->requests_count])->values(),
            'Daftar jenis izin & cuti.',
        );
    }

    /**
     * Tambah jenis izin & cuti
     */
    public function store(Request $request): JsonResponse
    {
        $type = LeaveType::query()->create($this->validated($request, null));

        return ApiResponse::success($type->payload(), 'Jenis izin & cuti berhasil ditambahkan.', 201);
    }

    /**
     * Ubah jenis izin & cuti
     */
    public function update(Request $request, LeaveType $leaveType): JsonResponse
    {
        $leaveType->update($this->validated($request, $leaveType));

        return ApiResponse::success($leaveType->refresh()->payload(), 'Jenis izin & cuti berhasil diperbarui.');
    }

    /**
     * Hapus jenis izin & cuti
     *
     * 422 bila sudah dipakai pengajuan.
     */
    public function destroy(LeaveType $leaveType): JsonResponse
    {
        if ($leaveType->requests()->exists()) {
            throw ValidationException::withMessages(['leave_type' => 'Jenis ini sudah dipakai pengajuan. Nonaktifkan saja, jangan dihapus.']);
        }
        $leaveType->delete();

        return ApiResponse::success(null, 'Jenis izin & cuti berhasil dihapus.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?LeaveType $current): array
    {
        $data = $request->validate([
            'group' => ['required', Rule::in(LeaveType::GROUPS)],
            'name' => ['required', 'string', 'max:100', Rule::unique('leave_types', 'name')->ignore($current?->id)],
            'attendance_code' => ['required', Rule::in([AttendanceCode::Work->value, AttendanceCode::Permission->value, AttendanceCode::Sick->value, AttendanceCode::Leave->value])],
            'unit' => ['required', Rule::in(LeaveType::UNITS)],
            'attachment_rule' => ['required', Rule::in(LeaveType::ATTACHMENT_RULES)],
            'attachment_over_days' => ['nullable', 'integer', 'min:0', 'max:365', 'required_if:attachment_rule,required_over_days'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ], [
            'name.unique' => 'Nama jenis sudah dipakai',
            'attachment_over_days.required_if' => 'Isi batas hari untuk lampiran wajib',
        ]);

        return [
            ...$data,
            'name' => trim($data['name']),
            'attachment_over_days' => $data['attachment_rule'] === 'required_over_days' ? (int) $data['attachment_over_days'] : null,
            'is_active' => $request->boolean('is_active', $current?->is_active ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? $current?->sort_order ?? (LeaveType::query()->max('sort_order') + 1)),
        ];
    }
}
