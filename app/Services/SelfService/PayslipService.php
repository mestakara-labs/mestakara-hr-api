<?php

namespace App\Services\SelfService;

use App\Enums\PayrollPeriodStatus;
use App\Models\Employee;
use App\Models\MobileNotification;
use App\Models\PayrollPeriod;
use App\Models\PayrollSnapshotRow;
use App\Models\PayslipReceipt;
use App\Models\SelfServiceSetting;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Payroll\PdfRenderer;
use Illuminate\Support\Carbon;

/**
 * SLIP UPAH DI APLIKASI (Bagian F6, PRD 4.11). Sumber angka = potret Daftar Upah saat periode DIKUNCI
 * (payroll_snapshot_rows); periode draf tidak pernah tampil. Slip terbit otomatis saat dikunci bila Aturan Pengajuan
 * payslip_auto_publish = true; buka kunci menarik slip periode itu. Dibuka / diunduh dicatat per slip.
 */
class PayslipService
{
    public function __construct(private PdfRenderer $pdf) {}

    /** Terbitkan slip semua karyawan periode itu (dipanggil saat periode dikunci). Hasil: jumlah slip baru. */
    public function publish(string $period, bool $force = false): int
    {
        if (! $force && ! SelfServiceSetting::current()->payslip_auto_publish) {
            return 0;
        }

        $label = (new AttendancePeriod($period))->label();
        $existing = PayslipReceipt::query()->where('period', $period)->pluck('employee_id')->flip();
        $count = 0;
        foreach (PayrollSnapshotRow::query()->where('period', $period)->with('employee')->get() as $row) {
            if (isset($existing[$row->employee_id])) {
                continue;
            }
            PayslipReceipt::query()->create(['period' => $period, 'employee_id' => $row->employee_id, 'published_at' => now(), 'notified_at' => now()]);
            MobileNotification::toEmployee($row->employee, 'payslip_published', 'Slip upah tersedia', "Slip upah periode {$label} sudah bisa dilihat.", ['period' => $period]);
            $count++;
        }

        return $count;
    }

    /** Tarik slip periode itu (dipanggil saat kunci periode dibuka). */
    public function unpublish(string $period): void
    {
        PayslipReceipt::query()->where('period', $period)->delete();
    }

    /** Kirim ulang notifikasi ke yang belum membuka slip. Hasil: jumlah notifikasi. */
    /** @param  list<string>|null  $employeeIds  null = semua yang belum membuka; daftar = karyawan itu saja (sudah dibuka pun dikirim) */
    public function remindUnopened(string $period, ?array $employeeIds = null): int
    {
        $label = (new AttendancePeriod($period))->label();
        $receipts = PayslipReceipt::query()->with('employee')->where('period', $period)
            ->when($employeeIds === null, fn ($query) => $query->whereNull('opened_at'), fn ($query) => $query->whereIn('employee_id', $employeeIds))
            ->get();
        foreach ($receipts as $receipt) {
            MobileNotification::toEmployee($receipt->employee, 'payslip_published', 'Slip upah tersedia', "Slip upah periode {$label} sudah bisa dilihat.", ['period' => $period]);
            $receipt->update(['notified_at' => now()]);
        }

        return $receipts->count();
    }

    /** Periode yang sudah dikunci & slip karyawan ini sudah terbit, terbaru dulu. */
    public function receiptsOf(Employee $employee)
    {
        return PayslipReceipt::query()
            ->where('employee_id', $employee->id)
            ->whereIn('period', PayrollPeriod::query()->where('status', PayrollPeriodStatus::Locked)->select('period'))
            ->orderByDesc('period')
            ->get();
    }

    public function row(string $period, string $employeeId): ?PayrollSnapshotRow
    {
        return PayrollSnapshotRow::query()->where('period', $period)->where('employee_id', $employeeId)->first();
    }

    /**
     * Isi slip (sama untuk HP & pratinjau web), sesuai mock_payroll.dart.
     *
     * @return array<string, mixed>
     */
    public function slip(PayrollSnapshotRow $row, bool $withEmployee = false): array
    {
        $earnings = array_values(array_filter([
            ['label' => "Upah harian × {$row->present_days} HK", 'amount' => (int) $row->base_pay],
            ['label' => 'Tunjangan Lembur', 'amount' => (int) $row->regular_overtime_pay],
            ['label' => 'Lembur DW', 'amount' => (int) $row->dw_overtime_pay],
            ['label' => 'Tunjangan Operasional', 'amount' => (int) $row->operational_allowance],
            ['label' => 'Insentif / Premi', 'amount' => (int) $row->incentive],
            ['label' => "Uang Makan ({$row->present_days} hari)", 'amount' => (int) $row->meal_allowance],
        ], fn (array $line) => $line['amount'] !== 0 || str_starts_with($line['label'], 'Upah harian')));
        $deductions = array_values(array_filter([
            ['label' => 'BPJS TK/KES', 'amount' => (int) $row->bpjs],
            ['label' => 'PPh21', 'amount' => (int) $row->pph21],
            ['label' => 'Unit', 'amount' => (int) $row->unit],
        ], fn (array $line) => $line['amount'] !== 0));

        $slip = [
            'period' => $row->period,
            'period_label' => (new AttendancePeriod($row->period))->label(),
            'status' => 'locked',
            'scheme' => $row->wage_type === null ? $row->employment_status : "{$row->wage_type} ({$row->employment_status})",
            'hke' => (int) $row->hke,
            'present_days' => (int) $row->present_days,
            'earnings' => $earnings,
            'deductions' => $deductions,
            'gross_pay' => (int) $row->gross,
            'total_deductions' => (int) $row->deductions_total,
            'net_pay' => (int) $row->net,
            'bank' => [
                'name' => $row->bank_name,
                'account_masked' => self::maskAccount($row->account_number),
                'holder' => $row->account_name,
            ],
            'pdf_url' => "/api/v1/mobile/payslips/{$row->period}/pdf",
        ];

        if ($withEmployee) {
            $slip['employee'] = [
                'name' => $row->name,
                'registration_number' => $row->registration_number,
                'position_name' => $row->position,
                'sub_unit_name' => $row->sub_unit_name,
            ];
        }

        return $slip;
    }

    /** PDF slip satu karyawan (dompdf lewat PdfRenderer). */
    public function pdf(PayrollSnapshotRow $row): string
    {
        $slip = $this->slip($row, true);
        $money = fn (int $value) => 'Rp '.number_format($value, 0, ',', '.');
        $lines = fn (array $items) => implode('', array_map(fn (array $line) => '<tr><td>'.e($line['label']).'</td><td class="r">'.$money($line['amount']).'</td></tr>', $items));

        $html = '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:11px}'
            .'table{width:100%;border-collapse:collapse}td{padding:3px 4px;border-bottom:1px solid #ddd}.r{text-align:right}'
            .'h1{font-size:15px;margin:0 0 4px}h2{font-size:12px;margin:12px 0 4px}</style></head><body>'
            .'<h1>Slip Upah '.e($slip['period_label']).'</h1>'
            .'<div>'.e($slip['employee']['name']).' · '.e((string) $slip['employee']['registration_number']).'</div>'
            .'<div>'.e((string) $slip['employee']['position_name']).' · '.e((string) $slip['employee']['sub_unit_name']).'</div>'
            .'<div>HKE '.$slip['hke'].' · Hadir '.$slip['present_days'].' hari · '.e((string) $slip['scheme']).'</div>'
            .'<h2>Pendapatan</h2><table>'.$lines($slip['earnings']).'<tr><td><b>Jumlah</b></td><td class="r"><b>'.$money($slip['gross_pay']).'</b></td></tr></table>'
            .'<h2>Potongan</h2><table>'.$lines($slip['deductions']).'<tr><td><b>Jumlah</b></td><td class="r"><b>'.$money($slip['total_deductions']).'</b></td></tr></table>'
            .'<h2>Diterima: '.$money($slip['net_pay']).'</h2>'
            .'<div>'.e((string) $slip['bank']['name']).' '.e((string) $slip['bank']['account_masked']).' a.n. '.e((string) $slip['bank']['holder']).'</div>'
            .'<p style="color:#666">Dicetak '.Carbon::now(config('hr.timezone'))->format('d/m/Y H:i').' dari aplikasi Mestakara HR.</p>'
            .'</body></html>';

        return $this->pdf->render($html, 'portrait', 'A5');
    }

    public static function maskAccount(?string $number): ?string
    {
        if ($number === null || $number === '') {
            return null;
        }
        $digits = preg_replace('/\s+/', '', $number);

        return '•••• '.mb_substr($digits, -4);
    }
}
