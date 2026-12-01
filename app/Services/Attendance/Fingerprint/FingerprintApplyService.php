<?php

namespace App\Services\Attendance\Fingerprint;

use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\FingerprintConversionStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayReference;
use App\Models\FingerprintConversion;
use App\Models\FingerprintConversionDay;
use App\Services\Attendance\AttendanceDayService;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Audit\AuditLogger;
use App\Services\Dashboard\DashboardCache;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * TERAPKAN & BATALKAN PENERAPAN konversi finger print.
 *
 * Terapkan (hanya draf): hasil FingerprintPreview ditulis lewat AttendanceDayService::writeMany (sumber finger_print;
 * data terakhir berlaku: hari mobile / atasan / manual yang ada scan diganti K, isi lamanya jadi referensi). Isi setiap hari SEBELUM ditulis disimpan di
 * fingerprint_conversion_days. Konversi lain yang masih diterapkan untuk periode + sub unit yang sama dan kelompoknya
 * DICAKUP konversi ini (Semua mencakup Semua / Casual / Daily Worker; Casual hanya Casual; Daily Worker hanya Daily
 * Worker) menjadi "digantikan". Periode upah dikunci -> 422 period_locked sebelum ada yang ditulis.
 *
 * Batalkan (hanya yang diterapkan): hari yang MASIH berasal dari konversi ini dipulihkan ke isi sebelumnya (termasuk
 * data mobile / manual yang diganti) dan referensi yang dibuat konversi ini untuk hari itu dihapus; hari yang sudah
 * diubah sumber lain dilewati. Konversi kembali draf; konversi yang tadinya digantikan kembali diterapkan.
 */
class FingerprintApplyService
{
    /** Isian attendance_days yang disimpan sebagai isi sebelumnya. */
    private const SNAPSHOT_FIELDS = [
        ...AttendanceDay::DATA_FIELDS, 'source', 'import_batch_id', 'fingerprint_conversion_id', 'updated_by',
    ];

    private const CHANGED = [AttendanceWriteOutcome::Created, AttendanceWriteOutcome::Updated, AttendanceWriteOutcome::Deleted];

    public function __construct(
        private FingerprintPreview $preview,
        private FingerprintMatcher $matcher,
        private AttendanceDayService $dayService,
    ) {}

    /**
     * @return array<string, mixed> apply_result
     */
    public function apply(FingerprintConversion $conversion): array
    {
        if ($conversion->status !== FingerprintConversionStatus::Draft) {
            throw ValidationException::withMessages(['conversion' => 'Hanya draf yang bisa diterapkan.']);
        }
        FingerprintConversionService::ensurePeriodNotLocked(new AttendancePeriod($conversion->period));

        return DB::transaction(function () use ($conversion) {
            $match = $this->matcher->match($conversion);
            $preview = $this->preview->build($conversion, $match);
            $previous = $this->snapshots($preview->writes);

            $outcomes = $this->dayService->writeMany($preview->writes, AttendanceSource::FingerPrint, conversion: $conversion);

            $now = now();
            $records = [];
            foreach ($preview->writes as $index => $write) {
                if (! in_array($outcomes[$index], self::CHANGED, true)) {
                    continue;
                }
                $records[] = [
                    'id' => (string) Str::uuid7(),
                    'fingerprint_conversion_id' => $conversion->id,
                    'employee_id' => $write['employee_id'],
                    'date' => $write['date'],
                    'outcome' => $outcomes[$index]->value,
                    'previous_values' => ($snapshot = $previous[$write['employee_id'].'|'.$write['date']] ?? null) === null ? null : json_encode($snapshot),
                    'created_at' => $now,
                ];
            }
            foreach (array_chunk($records, 500) as $chunk) {
                FingerprintConversionDay::query()->insert($chunk);
            }

            $superseded = FingerprintConversion::query()
                ->where('id', '!=', $conversion->id)
                ->where('period', $conversion->period)
                ->whereIn('employee_category', $conversion->employee_category->covered())
                ->where('status', FingerprintConversionStatus::Applied)
                ->where(fn ($query) => $conversion->sub_unit_id === null
                    ? $query->whereNull('sub_unit_id')
                    : $query->where('sub_unit_id', $conversion->sub_unit_id))
                ->orderByDesc('applied_at')
                ->orderByDesc('id')
                ->get();
            foreach ($superseded as $old) {
                $old->update(['status' => FingerprintConversionStatus::Superseded, 'superseded_by_id' => $conversion->id]);
            }

            $cells = collect($preview->rows)->flatMap(fn (array $row) => FingerprintPreview::fileCells($row['cells']));
            $user = auth()->user();
            $result = [
                'employees_filled' => $preview->summary['employees_filled'],
                'active_employees' => $match->inScope->count(),
                'k_days' => $preview->summary['k_days'],
                // kept_days = hari yang sudah K dari mobile / atasan; conflict_count = hari yang DIGANTI K.
                'kept_days' => $cells->where('flag', FingerprintPreview::FLAG_FROM_MOBILE)->count(),
                'conflict_count' => $preview->summary['conflict_count'],
                'unknown_id_count' => $match->summary['unknown_count'],
                'without_data_count' => $match->summary['without_fingerprint']['without_data'],
                'superseded' => ($first = $superseded->first()) === null ? null : ['id' => $first->id, 'file_name' => $first->file_name],
                'superseded_conversions' => $superseded->map(fn (FingerprintConversion $old) => ['id' => $old->id, 'file_name' => $old->file_name])->values()->all(),
                'applied_at' => $now->toIso8601String(),
                'applied_by' => $user === null ? null : ['id' => $user->id, 'name' => $user->name],
            ];

            $conversion->update([
                'status' => FingerprintConversionStatus::Applied,
                'applied_at' => $now,
                'applied_by' => $user?->id,
                'rules_snapshot' => $preview->rules,
                'apply_result' => $result,
                'superseded_by_id' => null,
            ]);

            AuditLogger::record(AuditAction::Applied, AuditEntity::FingerprintConversion, $conversion->id, $conversion->label(), [
                AuditLogger::change('karyawan_terisi', null, $result['employees_filled']),
                AuditLogger::change('hari_k', null, $result['k_days']),
                AuditLogger::change('hari_ditulis', null, count($records)),
                AuditLogger::change('diganti', null, $result['conflict_count']),
            ]);

            return $result;
        });
    }

    /**
     * reactivated = yang terakhir digantikan (kompatibel); reactivated_conversions = semua yang aktif kembali.
     *
     * @return array{restored_days: int, skipped_days: int, reactivated: array{id: string, file_name: string}|null, reactivated_conversions: list<array{id: string, file_name: string}>}
     */
    public function cancel(FingerprintConversion $conversion): array
    {
        if ($conversion->status !== FingerprintConversionStatus::Applied) {
            throw ValidationException::withMessages(['conversion' => 'Hanya konversi yang sedang diterapkan yang bisa dibatalkan.']);
        }
        FingerprintConversionService::ensurePeriodNotLocked(new AttendancePeriod($conversion->period));

        return DB::transaction(function () use ($conversion) {
            $restored = 0;
            $skipped = 0;
            $months = [];

            foreach ($conversion->days()->get() as $record) {
                $date = $record->date->toDateString();
                $current = AttendanceDay::query()
                    ->where('employee_id', $record->employee_id)
                    ->whereDate('date', $date)
                    ->lockForUpdate()
                    ->first();

                // Masih hasil konversi ini? Dihapus: hari itu masih kosong. Dibuat / diubah: masih bersumber konversi ini.
                $untouched = $record->outcome === AttendanceWriteOutcome::Deleted
                    ? $current === null
                    : $current !== null && $current->source === AttendanceSource::FingerPrint && $current->fingerprint_conversion_id === $conversion->id;
                if (! $untouched) {
                    $skipped++;

                    continue;
                }

                $this->restore($current, $record, $date);
                AttendanceDayReference::query()
                    ->where('replaced_by_conversion_id', $conversion->id)
                    ->where('employee_id', $record->employee_id)
                    ->whereDate('date', $date)
                    ->delete();
                $restored++;
                $months[substr($date, 0, 7)] = true;
            }

            $conversion->days()->delete();
            foreach (array_keys($months) as $month) {
                app(DashboardCache::class)->touchMonth($month);
            }

            // Semua yang digantikan konversi ini aktif kembali (kelompok "all" bisa menggantikan Casual DAN Daily Worker).
            $reactivated = FingerprintConversion::query()
                ->where('superseded_by_id', $conversion->id)
                ->where('status', FingerprintConversionStatus::Superseded)
                ->orderByDesc('applied_at')
                ->orderByDesc('id')
                ->get();
            foreach ($reactivated as $old) {
                $old->update(['status' => FingerprintConversionStatus::Applied, 'superseded_by_id' => null]);
            }

            $conversion->update([
                'status' => FingerprintConversionStatus::Draft,
                'applied_at' => null,
                'applied_by' => null,
                'rules_snapshot' => null,
                'apply_result' => null,
            ]);

            AuditLogger::record(AuditAction::Cancelled, AuditEntity::FingerprintConversion, $conversion->id, $conversion->label(), [
                AuditLogger::change('hari_dipulihkan', null, $restored),
                AuditLogger::change('hari_dilewati', null, $skipped),
            ]);

            return [
                'restored_days' => $restored,
                'skipped_days' => $skipped,
                'reactivated' => ($first = $reactivated->first()) === null ? null : ['id' => $first->id, 'file_name' => $first->file_name],
                'reactivated_conversions' => $reactivated->map(fn (FingerprintConversion $old) => ['id' => $old->id, 'file_name' => $old->file_name])->values()->all(),
            ];
        });
    }

    /** Kembalikan satu hari ke isi sebelum diterapkan (tanpa isi sebelumnya = hapus). */
    private function restore(?AttendanceDay $current, FingerprintConversionDay $record, string $date): void
    {
        $previous = $record->previous_values;

        if ($previous === null) {
            $current?->delete();

            return;
        }

        $day = $current ?? new AttendanceDay(['employee_id' => $record->employee_id, 'date' => $date]);
        $day->forceFill(Arr::only($previous, self::SNAPSHOT_FIELDS))->save();
    }

    /**
     * Isi hari yang akan ditulis, sebelum ditulis, dikunci "id karyawan|tanggal".
     *
     * @param  list<array{employee_id: string, date: string}>  $writes
     * @return array<string, array<string, mixed>>
     */
    private function snapshots(array $writes): array
    {
        if ($writes === []) {
            return [];
        }
        $wanted = array_flip(array_map(fn (array $write) => $write['employee_id'].'|'.$write['date'], $writes));
        $dates = array_column($writes, 'date');
        $snapshots = [];

        // Rentang tanggal (bukan whereIn): kolom date bisa tersimpan berikut jamnya (lihat AttendanceDayService).
        foreach (array_chunk(array_values(array_unique(array_column($writes, 'employee_id'))), 500) as $employeeIds) {
            AttendanceDay::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('date', '>=', min($dates))
                ->where('date', '<', Carbon::parse(max($dates))->addDay()->toDateString())
                ->lockForUpdate()
                ->get()
                ->each(function (AttendanceDay $day) use (&$snapshots, $wanted) {
                    $key = $day->employee_id.'|'.$day->date->toDateString();
                    if (isset($wanted[$key])) {
                        $snapshots[$key] = Arr::only($day->getAttributes(), self::SNAPSHOT_FIELDS);
                    }
                });
        }

        return $snapshots;
    }
}
