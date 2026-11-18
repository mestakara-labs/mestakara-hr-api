<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\PayrollPeriodStatus;
use App\Http\Controllers\Api\V1\Mobile\Concerns\RequiresSelfService;
use App\Http\Controllers\Controller;
use App\Models\PayrollPeriod;
use App\Models\PayrollSnapshotRow;
use App\Models\PayslipReceipt;
use App\Models\SelfServiceSetting;
use App\Services\Attendance\AttendancePeriod;
use App\Services\SelfService\PayslipService;
use App\Support\LocalTime;
use App\Support\Mobile\MobileException;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Slip upah di aplikasi (tahap 2, mock_payroll.dart). Hanya periode yang sudah DIKUNCI; hanya slip milik sendiri.
 *
 *   GET /mobile/payslips                    { items: [slip], draft_note, offline_allowed }
 *   GET /mobile/payslips/{period}           slip + employee (dicatat "dibuka")
 *   GET /mobile/payslips/{period}/pdf       PDF slip (dicatat "diunduh")
 */
class MobilePayslipController extends Controller
{
    use RequiresSelfService;

    public function __construct(private PayslipService $payslips) {}

    /**
     * Daftar slip upah
     */
    public function index(Request $request): JsonResponse
    {
        $this->ensureSelfService($request->user());
        $employee = $request->user()->employee;
        $items = [];
        foreach ($this->payslips->receiptsOf($employee) as $receipt) {
            $row = $this->payslips->row($receipt->period, $employee->id);
            if ($row !== null) {
                $items[] = $this->payslips->slip($row);
            }
        }

        $current = LocalTime::today()->subMonthNoOverflow()->format('Y-m');
        $currentLocked = PayrollPeriod::query()->where('period', $current)->where('status', PayrollPeriodStatus::Locked)->exists();

        return MobileResponse::ok([
            'items' => $items,
            'draft_note' => $currentLocked ? null : 'Periode '.(new AttendancePeriod($current))->label().' masih berstatus draf.',
            'offline_allowed' => SelfServiceSetting::current()->payslip_offline_allowed,
        ]);
    }

    /**
     * Rincian slip satu periode
     */
    public function show(Request $request, string $period): JsonResponse
    {
        [$receipt, $row] = $this->find($request, $period);
        if ($receipt->opened_at === null) {
            $receipt->update(['opened_at' => now()]);
        }

        return MobileResponse::ok($this->payslips->slip($row, true));
    }

    /**
     * Unduh slip (PDF)
     */
    public function pdf(Request $request, string $period): Response
    {
        [$receipt, $row] = $this->find($request, $period);
        $receipt->update(['downloaded_at' => now(), 'opened_at' => $receipt->opened_at ?? now()]);

        return response($this->payslips->pdf($row), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="slip-upah-'.$period.'.pdf"',
        ]);
    }

    /** @return array{0: PayslipReceipt, 1: PayrollSnapshotRow} */
    private function find(Request $request, string $period): array
    {
        $this->ensureSelfService($request->user());
        $employeeId = $request->user()->employee_id;
        $receipt = preg_match('/^\d{4}-\d{2}$/', $period)
            ? PayslipReceipt::query()->where('period', $period)->where('employee_id', $employeeId)->first()
            : null;
        $row = $receipt === null ? null : $this->payslips->row($period, $employeeId);
        if ($receipt === null || $row === null) {
            throw new MobileException(404, 'Slip periode ini belum tersedia.', 'not_found');
        }

        return [$receipt, $row];
    }
}
