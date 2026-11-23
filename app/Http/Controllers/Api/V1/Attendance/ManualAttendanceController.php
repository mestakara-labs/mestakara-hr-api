<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\ManualAttendanceRequest;
use App\Models\Employee;
use App\Models\ManualAttendance;
use App\Models\PayrollPeriod;
use App\Models\WorkGroup;
use App\Services\Attendance\ManualAttendanceService;
use App\Services\FileStorage;
use App\Support\ApiResponse;
use App\Support\SubUnitAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ABSEN MANUAL OLEH ATASAN / ADMIN (desain v2 Bagian E3, absen-manual.kelola).
 *
 *   GET  /manual-attendances/context?employee_id=&date=          isi form Per Karyawan
 *   GET  /manual-attendances/group-preview?work_group_id=&date=  isi tabel Per Regu
 *   POST /manual-attendances                                     simpan (multipart; lihat ManualAttendanceRequest)
 *   GET  /manual-attendances/{id}                                detail
 *   GET  /manual-attendances/{id}/attachment                     lampiran (tampil di tab baru)
 *   POST /manual-attendances/{id}/cancel                         { reason } batalkan
 *
 * Admin Sub Unit: karyawan yang bertugas di sub unitnya pada tanggal absen (per karyawan: 403; per regu: masuk failed).
 */
class ManualAttendanceController extends Controller
{
    public function __construct(private ManualAttendanceService $service) {}

    /** Cakupan akun yang sedang login (diambil per permintaan, bukan lewat constructor yang bisa dipakai ulang). */
    private function access(): SubUnitAccess
    {
        return app(SubUnitAccess::class);
    }

    /**
     * Isi form absen manual per karyawan
     */
    public function context(Request $request): JsonResponse
    {
        $request->validate([
            'employee_id' => ['required', 'string', 'exists:employees,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $employee = Employee::query()->findOrFail($request->input('employee_id'));
        $this->access()->ensureEmployeeOn($employee, $request->input('date'));

        return ApiResponse::success($this->service->context($employee, $request->input('date')), 'Data form absen manual.');
    }

    /**
     * Isi tabel absen manual per regu
     */
    public function groupPreview(Request $request): JsonResponse
    {
        $request->validate([
            'work_group_id' => ['required', 'string', 'exists:work_groups,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $group = WorkGroup::query()->findOrFail($request->input('work_group_id'));
        $this->access()->ensureSubUnit($group->sub_unit_id);

        return ApiResponse::success($this->service->groupPreview($group, $request->input('date')), 'Anggota regu untuk absen manual.');
    }

    /**
     * Simpan absen manual
     *
     * 422 bila periode upah dikunci, karyawan di luar sub unit admin, atau tanggal di masa depan. Per karyawan yang
     * dilewati (izin/cuti, sudah lengkap) atau gagal dilaporkan di skipped / failed.
     */
    public function store(ManualAttendanceRequest $request): JsonResponse
    {
        $common = $request->common();
        if (PayrollPeriod::isLockedOn($common['date'])) {
            throw ValidationException::withMessages(['date' => 'Periode upah tanggal ini sudah dikunci']);
        }

        $entries = $request->entries();
        if ($common['mode'] === 'work_group') {
            $group = WorkGroup::query()->findOrFail($common['work_group_id']);
            $this->access()->ensureSubUnit($group->sub_unit_id);
        }

        $allowed = [];
        $failed = [];
        foreach ($entries as $entry) {
            if ($this->access()->canAccessEmployeeOn($entry['employee_id'], $common['date'])) {
                $allowed[] = $entry;
            } elseif ($common['mode'] === 'employee') {
                throw ValidationException::withMessages(['employee_id' => 'Karyawan di luar sub unit Anda']);
            } else {
                $failed[] = ['employee_id' => $entry['employee_id'], 'message' => 'Karyawan di luar sub unit Anda'];
            }
        }

        $result = $this->service->store($common, $allowed, $request->file('attachment'), $request->user());
        $result['failed'] = [...$failed, ...$result['failed']];

        $status = $result['created'] === [] ? 200 : 201;

        return ApiResponse::success($result, count($result['created']).' absen manual disimpan.', $status);
    }

    /**
     * Detail absen manual
     */
    public function show(ManualAttendance $manualAttendance): JsonResponse
    {
        $this->access()->ensureEmployeeOn($manualAttendance->employee_id, $manualAttendance->date);

        return ApiResponse::success($this->service->detail($manualAttendance), 'Detail absen manual.');
    }

    /**
     * Lampiran absen manual
     */
    public function attachment(ManualAttendance $manualAttendance, FileStorage $files): StreamedResponse
    {
        $this->access()->ensureEmployeeOn($manualAttendance->employee_id, $manualAttendance->date);
        abort_if($manualAttendance->attachment === null, 404, 'Lampiran tidak ada.');

        return $files->respond($manualAttendance->attachment);
    }

    /**
     * Batalkan absen manual
     *
     * 422 bila periode dikunci atau sudah dibatalkan. Absen hari itu dihitung ulang dari absen aplikasi (bila ada).
     */
    public function cancel(Request $request, ManualAttendance $manualAttendance): JsonResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.required' => 'Alasan pembatalan wajib diisi']);
        $this->access()->ensureEmployeeOn($manualAttendance->employee_id, $manualAttendance->date);
        if ($manualAttendance->cancelled_at !== null) {
            throw ValidationException::withMessages(['manual_attendance' => 'Absen manual ini sudah dibatalkan']);
        }
        if (PayrollPeriod::isLockedOn($manualAttendance->date)) {
            throw ValidationException::withMessages(['manual_attendance' => 'Periode upah tanggal ini sudah dikunci']);
        }

        $manual = $this->service->cancel($manualAttendance, trim((string) $request->input('reason')), $request->user());

        return ApiResponse::success($this->service->detail($manual), 'Absen manual dibatalkan.');
    }
}
