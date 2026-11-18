<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\SelfServiceType;
use App\Http\Controllers\Api\V1\Mobile\Concerns\RequiresSelfService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Services\Mobile\EmployeeContext;
use App\Services\SelfService\LeaveStats;
use App\Services\SelfService\SelfServicePresenter;
use App\Services\SelfService\SelfServiceService;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Izin & cuti di aplikasi (tahap 2, mock_leave.dart). TANPA saldo: karyawan Casual hanya punya akumulasi.
 *
 *   GET  /mobile/leave-summary                  { year, leave_days_used, permit_days_used, pending_days,
 *                                                 by_type: [{name, days, hours}], permits_this_month, min_notice_days }
 *   GET  /mobile/leave-types                    jenis aktif
 *   GET  /mobile/leave-requests                 riwayat pengajuan izin & cuti
 *   POST /mobile/leave-requests                 multipart: leave_type_id, start_date, end_date, start_time, end_time,
 *                                               reason, substitute_id, phone, attachment
 *   POST /mobile/leave-requests/{id}/cancel     batalkan selama menunggu atasan
 *   GET  /mobile/leave-substitutes              rekan satu regu
 */
class MobileLeaveController extends Controller
{
    use RequiresSelfService;

    public function __construct(private SelfServicePresenter $presenter) {}

    /**
     * Ringkasan izin & cuti tahun ini
     */
    public function summary(Request $request, LeaveStats $stats): JsonResponse
    {
        $this->ensureSelfService($request->user());
        $employee = $request->user()->employee;
        $today = LocalTime::today();
        $accumulation = $stats->accumulation([$employee->id], $today->year)[$employee->id];

        return MobileResponse::ok([
            'year' => $today->year,
            'leave_days_used' => $accumulation['leave_days'],
            'permit_days_used' => $accumulation['permit_days'],
            'permit_hours_used' => $accumulation['permit_hours'],
            'pending_days' => $accumulation['pending_days'],
            'by_type' => array_map(fn (array $row) => ['name' => $row['name'], 'days' => $row['days'], 'hours' => $row['hours']], $accumulation['by_type']),
            'permits_this_month' => SelfServiceRequest::query()
                ->where('employee_id', $employee->id)
                ->where('type', SelfServiceType::Permit)
                ->whereNotIn('status', ['cancelled', 'rejected'])
                ->whereDateBetween('start_date', $today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString())
                ->count(),
            'min_notice_days' => SelfServiceSetting::current()->leave_min_notice_days,
            'attachment_max_mb' => SelfServiceSetting::current()->attachment_max_mb,
        ]);
    }

    /**
     * Jenis izin & cuti aktif
     */
    public function types(): JsonResponse
    {
        return MobileResponse::ok(LeaveType::query()->where('is_active', true)->ordered()->get()->map(fn (LeaveType $type) => $type->payload(false))->values());
    }

    /**
     * Riwayat pengajuan izin & cuti
     */
    public function index(Request $request): JsonResponse
    {
        $this->ensureSelfService($request->user());

        $requests = SelfServiceRequest::query()
            ->with(SelfServicePresenter::RELATIONS)
            ->where('employee_id', $request->user()->employee_id)
            ->whereIn('type', [SelfServiceType::Permit->value, SelfServiceType::Leave->value])
            ->orderByDesc('start_date')
            ->orderByDesc('submitted_at')
            ->limit(200)
            ->get();

        return MobileResponse::ok($requests->map(fn (SelfServiceRequest $item) => $this->presenter->mobileRequest($item))->values());
    }

    /**
     * Ajukan izin / cuti
     *
     * Kode tolak: too_late (lewat batas H-n), attachment_required, overlap, validation_failed, not_allowed.
     */
    public function store(Request $request, SelfServiceService $service): JsonResponse
    {
        $this->ensureSelfService($request->user());
        $maxKb = SelfServiceSetting::current()->attachment_max_mb * 1024;
        $input = $request->validate([
            'leave_type_id' => ['nullable', 'string', 'required_without:type'],
            /** Nama jenis (cadangan kompatibilitas bila leave_type_id kosong). */
            'type' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', 'in:permit,leave'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'all_day' => ['nullable'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:1000'],
            'substitute_id' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:30'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', "max:{$maxKb}"],
        ], [
            'reason.required' => 'Alasan wajib diisi.',
            'attachment.mimes' => 'Lampiran harus PDF atau JPG.',
            'attachment.max' => 'Lampiran maksimal '.($maxKb / 1024).' MB.',
        ]);

        $created = $service->submitLeave($request->user(), $input, $request->file('attachment'));

        return MobileResponse::ok($this->presenter->mobileRequest($created->refresh()), status: 201);
    }

    /**
     * Batalkan pengajuan
     */
    public function cancel(Request $request, string $id, SelfServiceService $service): JsonResponse
    {
        $item = SelfServiceRequest::query()->find($id) ?? throw new MobileException(404, 'Pengajuan tidak ditemukan.', 'not_found');

        return MobileResponse::ok($this->presenter->mobileRequest($service->cancel($request->user(), $item)));
    }

    /**
     * Pilihan pengganti
     *
     * Rekan satu regu hari ini.
     */
    public function substitutes(Request $request, SelfServiceService $service, EmployeeContext $context): JsonResponse
    {
        $employees = Employee::query()->whereKey($service->coworkerIds($request->user()->employee))->orderBy('name')->get();

        return MobileResponse::ok($employees->map(function (Employee $employee) use ($context) {
            $main = $context->mainAssignment($employee);

            return [
                'id' => $employee->id,
                'name' => $employee->name,
                'position' => trim(($main?->position?->title ?? '-').' · '.($main?->subUnit?->name ?? '-')),
            ];
        })->values());
    }
}
