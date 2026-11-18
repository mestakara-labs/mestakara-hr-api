<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Slip upah satu karyawan satu periode yang terbit di aplikasi (dibuat saat periode Daftar Upah dikunci). */
#[Fillable(['period', 'employee_id', 'published_at', 'opened_at', 'downloaded_at', 'notified_at'])]
class PayslipReceipt extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'opened_at' => 'datetime',
            'downloaded_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
