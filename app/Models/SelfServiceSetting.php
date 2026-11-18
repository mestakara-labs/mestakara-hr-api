<?php

namespace App\Models;

use App\Enums\EmploymentStatus;
use App\Models\Concerns\Auditable;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Aturan Pengajuan layanan mandiri (satu baris). Baca dengan SelfServiceSetting::current().
 *
 * Keputusan pemilik 18 Nov 2026: dibuka untuk Karyawan Casual dulu; cuti paling lambat H-3; lembur paling lambat H+2;
 * slip tidak disimpan di HP (payslip_offline_allowed = false).
 */
#[Fillable([
    'eligible_employment_statuses', 'leave_min_notice_days', 'attachment_max_mb', 'employee_cancel_rule',
    'overtime_record_max_days_after', 'overtime_min_start_after_shift_minutes', 'supervisor_reminder_days',
    'payslip_auto_publish', 'payslip_offline_allowed', 'updated_by',
])]
class SelfServiceSetting extends Model
{
    use Auditable, HasUuids;

    public const CANCEL_WHILE_PENDING = 'while_pending';

    public const CANCEL_NEVER = 'never';

    /** Nilai bawaan saat baris pertama dibuat. */
    public const DEFAULTS = [
        'leave_min_notice_days' => 3,
        'attachment_max_mb' => 2,
        'employee_cancel_rule' => self::CANCEL_WHILE_PENDING,
        'overtime_record_max_days_after' => 2,
        'overtime_min_start_after_shift_minutes' => null,
        'supervisor_reminder_days' => 2,
        'payslip_auto_publish' => true,
        'payslip_offline_allowed' => false,
    ];

    protected function casts(): array
    {
        return [
            'eligible_employment_statuses' => 'array',
            'leave_min_notice_days' => 'integer',
            'attachment_max_mb' => 'integer',
            'overtime_record_max_days_after' => 'integer',
            'overtime_min_start_after_shift_minutes' => 'integer',
            'supervisor_reminder_days' => 'integer',
            'payslip_auto_publish' => 'boolean',
            'payslip_offline_allowed' => 'boolean',
        ];
    }

    public function auditLabel(): ?string
    {
        return 'Aturan Pengajuan';
    }

    /** Pengaturan yang berlaku (dibuat dengan nilai bawaan bila belum ada). */
    public static function current(): self
    {
        // Baris bawaan bukan perubahan pengguna: tidak dicatat di log audit.
        return self::query()->first() ?? AuditLogger::withoutAuditing(fn () => self::query()->create([
            ...self::DEFAULTS,
            'eligible_employment_statuses' => [EmploymentStatus::Casual->value],
        ]));
    }

    /** Status kepegawaian ini boleh memakai layanan mandiri? */
    public function allowsEmploymentStatus(?string $status): bool
    {
        return $status !== null && in_array($status, $this->eligible_employment_statuses ?? [], true);
    }
}
