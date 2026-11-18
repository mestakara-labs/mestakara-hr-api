<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Models\SelfServiceSetting;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ATURAN PENGAJUAN (Bagian F2, layanan-mandiri.atur). Diperiksa server di endpoint mobile dan dikirim ke HP sebagai keterangan.
 *
 *   GET /self-service-settings
 *   PUT /self-service-settings   { eligible_employment_statuses, leave_min_notice_days, attachment_max_mb,
 *                                  employee_cancel_rule, overtime_record_max_days_after,
 *                                  overtime_min_start_after_shift_minutes (null = ikut Pengaturan Lembur),
 *                                  supervisor_reminder_days, payslip_auto_publish, payslip_offline_allowed }
 */
class SelfServiceSettingController extends Controller
{
    /**
     * Aturan pengajuan
     */
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload(SelfServiceSetting::current()), 'Aturan pengajuan.');
    }

    /**
     * Ubah aturan pengajuan
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'eligible_employment_statuses' => ['required', 'array', 'min:1'],
            'eligible_employment_statuses.*' => [Rule::in(EmploymentStatus::values())],
            'leave_min_notice_days' => ['required', 'integer', 'min:0', 'max:60'],
            'attachment_max_mb' => ['required', 'integer', 'min:1', 'max:10'],
            'employee_cancel_rule' => ['required', Rule::in([SelfServiceSetting::CANCEL_WHILE_PENDING, SelfServiceSetting::CANCEL_NEVER])],
            'overtime_record_max_days_after' => ['required', 'integer', 'min:0', 'max:31'],
            'overtime_min_start_after_shift_minutes' => ['present', 'nullable', 'integer', 'min:0', 'max:480'],
            'supervisor_reminder_days' => ['required', 'integer', 'min:1', 'max:30'],
            'payslip_auto_publish' => ['required', 'boolean'],
            'payslip_offline_allowed' => ['required', 'boolean'],
        ]);

        $settings = SelfServiceSetting::current();
        $settings->update([...$data, 'eligible_employment_statuses' => array_values(array_unique($data['eligible_employment_statuses'])), 'updated_by' => $request->user()->id]);

        return ApiResponse::success($this->payload($settings->refresh()), 'Aturan pengajuan berhasil disimpan.');
    }

    private function payload(SelfServiceSetting $settings): array
    {
        return [
            'eligible_employment_statuses' => $settings->eligible_employment_statuses,
            'leave_min_notice_days' => $settings->leave_min_notice_days,
            'attachment_max_mb' => $settings->attachment_max_mb,
            'employee_cancel_rule' => $settings->employee_cancel_rule,
            'overtime_record_max_days_after' => $settings->overtime_record_max_days_after,
            'overtime_min_start_after_shift_minutes' => $settings->overtime_min_start_after_shift_minutes,
            'supervisor_reminder_days' => $settings->supervisor_reminder_days,
            'payslip_auto_publish' => $settings->payslip_auto_publish,
            'payslip_offline_allowed' => $settings->payslip_offline_allowed,
            'updated_at' => $settings->updated_at?->toIso8601String(),
        ];
    }
}
