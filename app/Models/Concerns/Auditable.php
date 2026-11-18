<?php

namespace App\Models\Concerns;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Model yang DICATAT DI LOG AUDIT: setiap dibuat / diubah / dihapus lewat model menulis satu entri audit_logs
 * berisi isian yang berubah (nilai lama -> baru). Jenis datanya diambil dari AuditEntity::ofModel().
 *
 *   - Tidak pernah dicatat: id, created_at, updated_at, password, remember_token, + auditExcluded() model.
 *   - Ubah tanpa isian yang tercatat (mis. hanya last_login_at) = tidak dicatat.
 *   - Label default: name / title / code, atau nama karyawan (relasi employee). Timpa auditLabel() bila perlu.
 *
 * Perubahan lewat query massal (Model::query()->update(), DB::table) atau pivot tidak memicu event; catat manual
 * dengan AuditLogger::record().
 */
trait Auditable
{
    /** Isian yang tidak pernah dicatat. */
    private static array $alwaysExcluded = ['id', 'created_at', 'updated_at', 'password', 'remember_token'];

    public static function bootAuditable(): void
    {
        static::created(function (Model $model) {
            $model->writeAudit(AuditAction::Created, array_fill_keys(array_keys($model->getAttributes()), null), $model->getAttributes());
        });

        static::updated(function (Model $model) {
            $changed = $model->getChanges();
            $model->writeAudit(AuditAction::Updated, array_intersect_key($model->getPrevious(), $changed), $changed);
        });

        static::deleted(function (Model $model) {
            $model->writeAudit(AuditAction::Deleted, $model->getRawOriginal(), array_fill_keys(array_keys($model->getRawOriginal()), null));
        });
    }

    /** Label yang mudah dibaca untuk log, mis. "Ani (7761)" atau "Shift Pagi". */
    public function auditLabel(): ?string
    {
        foreach (['name', 'title', 'code'] as $attribute) {
            if (filled($this->getAttribute($attribute))) {
                return (string) $this->getAttribute($attribute);
            }
        }

        if (method_exists($this, 'employee') && $this->getAttribute('employee_id') !== null && ($employee = $this->employee) !== null) {
            return $employee->registration_number ? "{$employee->name} ({$employee->registration_number})" : $employee->name;
        }

        return AuditEntity::ofModel($this)->label();
    }

    /**
     * Isian tambahan yang tidak dicatat untuk model ini.
     *
     * @return list<string>
     */
    public function auditExcluded(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $oldRaw  nilai mentah lama [isian => nilai]
     * @param  array<string, mixed>  $newRaw  nilai mentah baru [isian => nilai]
     */
    private function writeAudit(AuditAction $action, array $oldRaw, array $newRaw): void
    {
        if (! AuditLogger::isEnabled()) {
            return;
        }

        $excluded = [...self::$alwaysExcluded, ...$this->auditExcluded()];
        $changes = [];
        foreach (array_unique([...array_keys($oldRaw), ...array_keys($newRaw)]) as $field) {
            if (in_array($field, $excluded, true)) {
                continue;
            }
            $old = AuditLogger::text($this->castForAudit($field, $oldRaw[$field] ?? null));
            $new = AuditLogger::text($this->castForAudit($field, $newRaw[$field] ?? null));
            if ($old !== $new) {
                $changes[] = ['field' => $field, 'old_value' => $old, 'new_value' => $new];
            }
        }

        if ($changes === [] && $action === AuditAction::Updated) {
            return;
        }

        AuditLogger::record($action, AuditEntity::ofModel($this), (string) $this->getKey(), $this->auditLabel(), $changes);
    }

    /** Nilai mentah dari database diubah memakai cast model (tanggal, enum, boolean) supaya mudah dibaca. */
    private function castForAudit(string $field, mixed $raw): mixed
    {
        if ($raw === null || ! $this->hasCast($field)) {
            return $raw;
        }

        try {
            return $this->newInstance()->setRawAttributes([$field => $raw])->getAttribute($field);
        } catch (Throwable) {
            return $raw;
        }
    }
}
