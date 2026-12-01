<?php

namespace App\Models;

use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Satu baris LEMBUR (tabel overtime_entries): satu karyawan, satu tanggal, satu rentang jam.
 * Jam selesai ≤ jam mulai = lewat tengah malam. Jam dibayar & rupiahnya dihitung saat perhitungan upah.
 *
 * Lembur pada periode upah yang sudah DIKUNCI tidak bisa ditambah, diubah, atau dihapus (409).
 */
#[Fillable([
    'employee_id', 'date', 'start_time', 'end_time', 'duration_minutes', 'overtime_type', 'description',
    'source', 'import_batch_id', 'created_by', 'updated_by',
    'replaced_at', 'replaced_by_source', 'replaced_by_import_batch_id', 'replaced_by_entry_id', 'replaced_by',
])]
class OvertimeEntry extends Model
{
    use HasUuids;

    /**
     * Global scope: hanya lembur yang BERLAKU. Lembur yang diganti lembur jenis sama dari sumber lain (replaced_at terisi)
     * adalah referensi dan tidak dihitung di mana pun (rekap, upah, target DW, batas jam, template, daftar lembur).
     * Baca referensi dengan OvertimeEntry::withReplaced() / onlyReplaced().
     */
    public const ACTIVE_SCOPE = 'active';

    protected static function booted(): void
    {
        static::addGlobalScope(self::ACTIVE_SCOPE, fn (Builder $query) => $query->whereNull($query->qualifyColumn('replaced_at')));

        static::saving(function (OvertimeEntry $entry) {
            PayrollPeriod::ensureNotLockedOn($entry->date);
            if ($entry->isDirty('date') && $entry->getOriginal('date') !== null) {
                PayrollPeriod::ensureNotLockedOn($entry->getOriginal('date'));
            }
        });

        static::deleting(fn (OvertimeEntry $entry) => PayrollPeriod::ensureNotLockedOn($entry->date));
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'duration_minutes' => 'integer',
            'overtime_type' => OvertimeType::class,
            'source' => OvertimeSource::class,
            'replaced_at' => 'datetime',
            'replaced_by_source' => OvertimeSource::class,
        ];
    }

    /** Semua lembur, termasuk yang sudah diganti (referensi). */
    public static function withReplaced(): Builder
    {
        return static::query()->withoutGlobalScope(self::ACTIVE_SCOPE);
    }

    /** Hanya lembur yang sudah diganti (referensi). */
    public static function onlyReplaced(): Builder
    {
        return static::withReplaced()->whereNotNull('replaced_at');
    }

    public function isReplaced(): bool
    {
        return $this->replaced_at !== null;
    }

    /**
     * Tandai diganti lembur dari sumber lain (tidak dihapus). Periode dikunci -> 409 (hook saving).
     * $batch = unggahan pengganti; $byEntry = lembur pengganti (tambah / ubah manual, persetujuan mobile).
     * Lembur hasil pengajuan mobile: karyawan diberi tahu "Disesuaikan oleh admin".
     */
    public function markReplaced(OvertimeSource $by, ?AttendanceImportBatch $batch = null, ?OvertimeEntry $byEntry = null): void
    {
        $this->forceFill([
            'replaced_at' => now(),
            'replaced_by_source' => $by,
            'replaced_by_import_batch_id' => $batch?->id,
            'replaced_by_entry_id' => $byEntry?->id,
            'replaced_by' => auth()->id(),
        ])->save();

        if ($this->source === OvertimeSource::Mobile) {
            $request = SelfServiceRequest::query()->where('overtime_entry_id', $this->id)->first();
            MobileNotification::toEmployee(
                $this->employee,
                'overtime_adjusted',
                'Lembur disesuaikan',
                'Lembur '.$this->date->translatedFormat('j M Y').' '.substr($this->start_time, 0, 5).'–'.substr($this->end_time, 0, 5).' disesuaikan oleh admin.',
                $request === null ? ['overtime_entry_id' => $this->id] : ['request_id' => $request->id, 'overtime_entry_id' => $this->id],
            );
        }
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(AttendanceImportBatch::class, 'import_batch_id');
    }

    /** Akun yang mengganti lembur ini (lihat markReplaced). */
    public function replacer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replaced_by');
    }

    /** Lembur pengganti (tambah / ubah manual, persetujuan mobile); null untuk penggantian oleh unggahan. */
    public function replacementEntry(): BelongsTo
    {
        return $this->belongsTo(OvertimeEntry::class, 'replaced_by_entry_id')->withoutGlobalScope(self::ACTIVE_SCOPE);
    }

    /** Pengajuan lembur mobile yang menghasilkan baris ini (null = bukan hasil persetujuan). */
    public function selfServiceRequest(): HasOne
    {
        return $this->hasOne(SelfServiceRequest::class, 'overtime_entry_id');
    }

    /** Akun yang terakhir menyimpan baris ini (tanpa riwayat perubahan; penyimpan terakhir yang berlaku). */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Durasi lembur (menit) dari jam mulai & selesai "HH:MM"; selesai ≤ mulai = lewat tengah malam. */
    public static function minutesBetween(string $startTime, string $endTime): int
    {
        $start = (int) substr($startTime, 0, 2) * 60 + (int) substr($startTime, 3, 2);
        $end = (int) substr($endTime, 0, 2) * 60 + (int) substr($endTime, 3, 2);

        return $end > $start ? $end - $start : $end + 24 * 60 - $start;
    }
}
