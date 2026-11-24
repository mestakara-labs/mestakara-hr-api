<?php

namespace App\Http\Controllers\Api\V1\SelfService;

use App\Enums\Ability;
use App\Enums\PayrollPeriodStatus;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollSnapshotRow;
use App\Models\PayslipReceipt;
use App\Models\User;
use App\Services\Employee\EmployeeIdentity;
use App\Services\SelfService\PayslipService;
use App\Support\ApiResponse;
use App\Support\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * SLIP UPAH DI APLIKASI (Bagian F6, layanan-mandiri.atur; angka upah hanya untuk upah.kelola).
 *
 *   GET  /payslips?period=&search=&status[]=published|opened|downloaded|no_account (banyak nilai / koma)&page=&per_page=(n|all)
 *        item: { employee (bentuk seragam Bagian A, pada akhir periode), payroll_group_name, net_pay | null,
 *                bank: {name, account_masked}, status, published_at, opened_at, downloaded_at }
 *   GET  /payslips/summary?period=     { period, locked, published, locked_at, opened, downloaded, no_account }
 *   GET  /payslips/{period}/{employee} rincian slip seperti di HP (angka null tanpa upah.kelola)
 *   POST /payslips/{period}/publish    terbitkan manual (bila terbit otomatis dimatikan)
 *   GET  /payslips/{period}/{employee}/pdf   PDF slip yang sama dengan di aplikasi (upah.kelola; 404 bila belum terbit)
 *   POST /payslips/{period}/notify     { employee_ids?: [] } kirim ulang notifikasi: ke karyawan itu saja, atau
 *                                      (tanpa employee_ids) ke semua yang belum membuka
 */
class PayslipController extends Controller
{
    public function __construct(private PayslipService $payslips) {}

    /**
     * Daftar slip per karyawan
     */
    public function index(Request $request): JsonResponse
    {
        if (is_string($request->input('status'))) {
            $request->merge(['status' => array_values(array_filter(explode(',', $request->input('status')), 'strlen'))]);
        }
        $request->validate([
            'period' => ['required', 'date_format:Y-m'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'array'],
            'status.*' => ['in:published,opened,downloaded,no_account'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);
        $period = $request->input('period');
        $search = trim((string) $request->input('search'));
        $withPay = $request->user()->hasAbility(Ability::PayrollManage);

        $query = PayslipReceipt::query()
            ->with(['employee.user', ...EmployeeIdentity::relationsVia()])
            ->where('period', $period)
            ->when($search !== '', fn (Builder $query) => $query->whereHas('employee', fn (Builder $employee) => $employee
                ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                ->orWhere('registration_number', 'like', "%{$search}%")))
            ->when((array) $request->input('status', []), fn (Builder $query, array $statuses) => $query->where(function (Builder $any) use ($statuses) {
                foreach (array_unique($statuses) as $status) {
                    $any->orWhere(fn (Builder $one) => match ($status) {
                        'downloaded' => $one->whereNotNull('downloaded_at')->whereHas('employee.user'),
                        'opened' => $one->whereNotNull('opened_at')->whereNull('downloaded_at')->whereHas('employee.user'),
                        'published' => $one->whereNull('opened_at')->whereHas('employee.user'),
                        'no_account' => $one->whereDoesntHave('employee.user'),
                    });
                }
            }))
            ->orderBy(Employee::query()->select('name')->whereColumn('employees.id', 'payslip_receipts.employee_id'));

        $rows = PayrollSnapshotRow::query()->where('period', $period)->get()->keyBy('employee_id');
        $periodEnd = Carbon::createFromFormat('Y-m-d', "{$period}-01")->endOfMonth()->startOfDay();

        return ApiResponse::success(Paginated::of($query, $request->input('per_page'), $request->input('page'), function (PayslipReceipt $receipt) use ($rows, $withPay, $periodEnd) {
            $row = $rows->get($receipt->employee_id);

            return [
                // Jabatan & sub unit mengikuti potret Daftar Upah yang dikunci (sumber angka slip).
                'employee' => [
                    ...EmployeeIdentity::of($receipt->employee, $periodEnd),
                    'position_title' => $row?->position,
                    'sub_unit_name' => $row?->sub_unit_name,
                ],
                'payroll_group_name' => $row?->payroll_group_name,
                'net_pay' => $withPay ? ($row === null ? null : (int) $row->net) : null,
                'bank' => ['name' => $row?->bank_name, 'account_masked' => PayslipService::maskAccount($row?->account_number)],
                'status' => self::statusOf($receipt),
                'published_at' => $receipt->published_at?->toIso8601String(),
                'opened_at' => $receipt->opened_at?->toIso8601String(),
                'downloaded_at' => $receipt->downloaded_at?->toIso8601String(),
            ];
        }), 'Daftar slip upah.');
    }

    /**
     * Ringkasan slip satu periode
     */
    public function summary(Request $request): JsonResponse
    {
        $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $period = $request->input('period');
        $lock = PayrollPeriod::query()->where('period', $period)->first();
        $receipts = PayslipReceipt::query()->with('employee.user')->where('period', $period)->get();

        return ApiResponse::success([
            'period' => $period,
            'locked' => $lock?->status === PayrollPeriodStatus::Locked,
            'locked_at' => $lock?->locked_at?->toIso8601String(),
            'published' => $receipts->count(),
            'opened' => $receipts->whereNotNull('opened_at')->count(),
            'downloaded' => $receipts->whereNotNull('downloaded_at')->count(),
            'no_account' => $receipts->filter(fn (PayslipReceipt $receipt) => $receipt->employee?->user === null)->count(),
        ], 'Ringkasan slip upah.');
    }

    /**
     * Pratinjau slip
     */
    public function show(Request $request, string $period, Employee $employee): JsonResponse
    {
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $period) === 1, 404);
        $row = $this->payslips->row($period, $employee->id);
        abort_if($row === null, 404, 'Slip periode ini belum ada (periode belum dikunci).');

        $slip = $this->payslips->slip($row, true);
        if (! $request->user()->hasAbility(Ability::PayrollManage)) {
            $slip = $this->withoutAmounts($slip);
        }
        $receipt = PayslipReceipt::query()->where('period', $period)->where('employee_id', $employee->id)->first();

        return ApiResponse::success([...$slip, 'receipt' => $receipt === null ? null : [
            'status' => self::statusOf($receipt->load('employee.user')),
            'published_at' => $receipt->published_at->toIso8601String(),
            'opened_at' => $receipt->opened_at?->toIso8601String(),
            'downloaded_at' => $receipt->downloaded_at?->toIso8601String(),
        ]], 'Slip upah.');
    }

    /**
     * Unduh PDF slip (web admin)
     *
     * PDF sama dengan yang diunduh karyawan di aplikasi; tidak mengubah status dibuka/diunduh karyawan.
     */
    public function pdf(string $period, Employee $employee): Response
    {
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $period) === 1, 404);
        $published = PayslipReceipt::query()->where('period', $period)->where('employee_id', $employee->id)->exists();
        $row = $published ? $this->payslips->row($period, $employee->id) : null;
        abort_if($row === null, 404, 'Slip periode ini belum terbit.');
        $fileName = "Slip Upah {$employee->name} {$period}.pdf";

        return response($this->payslips->pdf($row), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.Str::ascii($fileName).'"; filename*=UTF-8\'\''.rawurlencode($fileName),
        ]);
    }

    /**
     * Terbitkan slip periode ini
     */
    public function publish(string $period): JsonResponse
    {
        abort_unless(PayrollPeriod::query()->where('period', $period)->where('status', PayrollPeriodStatus::Locked)->exists(), 422, 'Periode belum dikunci.');

        return ApiResponse::success(['published' => $this->payslips->publish($period, true)], 'Slip upah diterbitkan.');
    }

    /**
     * Kirim ulang notifikasi
     */
    public function notify(Request $request, string $period): JsonResponse
    {
        $request->validate(['employee_ids' => ['nullable', 'array', 'max:500'], 'employee_ids.*' => ['string']]);
        $employeeIds = $request->filled('employee_ids') ? array_values(array_unique($request->input('employee_ids'))) : null;

        return ApiResponse::success(['notified' => $this->payslips->remindUnopened($period, $employeeIds)], 'Notifikasi slip dikirim ulang.');
    }

    private static function statusOf(PayslipReceipt $receipt): string
    {
        return match (true) {
            ! $receipt->employee?->user instanceof User => 'no_account',
            $receipt->downloaded_at !== null => 'downloaded',
            $receipt->opened_at !== null => 'opened',
            default => 'published',
        };
    }

    private function withoutAmounts(array $slip): array
    {
        $hide = fn (array $lines) => array_map(fn (array $line) => [...$line, 'amount' => null], $lines);

        return [...$slip, 'earnings' => $hide($slip['earnings']), 'deductions' => $hide($slip['deductions']), 'gross_pay' => null, 'total_deductions' => null, 'net_pay' => null];
    }
}
