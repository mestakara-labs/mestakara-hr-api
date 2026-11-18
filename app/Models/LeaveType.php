<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Jenis Izin & Cuti (tabel leave_types). Tanpa saldo: yang dicatat hanya akumulasi per jenis per tahun.
 *
 *   group            permit (izin) | leave (cuti)
 *   attendance_code  kode kehadiran yang diisi ke attendance_days saat diverifikasi (C, S, I; K = tetap bekerja)
 *   unit             day (hari kalender) | workday (hari kerja menurut jadwal) | hour (jam)
 *   attachment_rule  none | optional | required | required_over_days (wajib bila lebih dari attachment_over_days hari)
 */
#[Fillable(['group', 'name', 'attendance_code', 'unit', 'attachment_rule', 'attachment_over_days', 'is_active', 'sort_order'])]
class LeaveType extends Model
{
    use Auditable, HasUuids;

    public const GROUPS = ['permit', 'leave'];

    public const UNITS = ['day', 'workday', 'hour'];

    public const ATTACHMENT_RULES = ['none', 'optional', 'required', 'required_over_days'];

    protected function casts(): array
    {
        return [
            'attachment_over_days' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function requests(): HasMany
    {
        return $this->hasMany(SelfServiceRequest::class);
    }

    /** @param  Builder<LeaveType>  $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name');
    }

    public function isHourly(): bool
    {
        return $this->unit === 'hour';
    }

    /** Lampiran wajib untuk durasi (hari) ini? */
    public function requiresAttachment(float $days): bool
    {
        return match ($this->attachment_rule) {
            'required' => true,
            'required_over_days' => $days > (int) $this->attachment_over_days,
            default => false,
        };
    }

    /** Bentuk untuk aplikasi & web. */
    public function payload(bool $withStatus = true): array
    {
        return [
            'id' => $this->id,
            'group' => $this->group,
            'name' => $this->name,
            'attendance_code' => $this->attendance_code,
            'unit' => $this->unit,
            'attachment_rule' => $this->attachment_rule,
            'attachment_over_days' => $this->attachment_over_days,
            ...($withStatus ? ['is_active' => $this->is_active, 'sort_order' => $this->sort_order] : []),
        ];
    }
}
