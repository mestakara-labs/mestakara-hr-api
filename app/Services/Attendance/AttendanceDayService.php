<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceReviewStatus;
use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayReference;
use App\Models\AttendanceEvent;
use App\Models\AttendanceEventReview;
use App\Models\AttendanceImportBatch;
use App\Models\FingerprintConversion;
use App\Models\PayrollPeriod;
use App\Services\Dashboard\DashboardCache;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SATU-SATUNYA pintu untuk menulis absensi harian (attendance_days) — dipakai unggah Excel, Konversi Finger Print,
 * absen mobile / atasan, pengajuan yang disetujui, dan koreksi admin. DATA TERAKHIR yang berlaku, dari sumber apa pun
 * (keputusan pemilik 1 Des 2026; tidak ada lagi prioritas sumber). Aturannya, berurutan:
 *
 *   1. Periode upah tanggal itu DIKUNCI           -> tidak diubah                          (Dikunci)
 *   2. Belum ada data hari itu                     -> dibuat                                (Dibuat)
 *   3. Isinya sama dengan yang tersimpan           -> tidak diubah                          (Tidak Berubah)
 *   4. Selain itu                                  -> diubah, sumber hari itu ikut berganti (Diubah)
 *
 * MENGOSONGKAN satu hari (sel kosong = tidak masuk) memakai aturan yang sama: barisnya dihapus (Dihapus);
 * hari yang memang belum ada = Tidak Berubah.
 *
 * REFERENSI: kalau kode berubah (atau hari dikosongkan) dan sumber lama BERBEDA dengan sumber baru, isi lama disimpan
 * di attendance_day_references (satu per karyawan + tanggal + sumber lama; yang lebih baru menimpa). Referensi tidak
 * dihitung di mana pun. Sumber sama (mis. Excel -> Excel, manual -> manual) tidak membuat referensi.
 *
 * Hanya data TERAKHIR yang disimpan di attendance_days: source, import_batch_id, fingerprint_conversion_id,
 * updated_by, updated_at.
 *
 *   write()      satu tanggal
 *   clear()      kosongkan satu tanggal
 *   writeMany()  banyak tanggal sekaligus (impor Excel) — aturan sama; write() & clear() juga memakainya.
 *                Data lama dimuat sekali dan baris baru disimpan per kelompok, jadi ribuan tanggal tetap cepat.
 */
class AttendanceDayService
{
    /** Banyaknya baris per perintah INSERT massal. */
    private const CHUNK = 500;

    /**
     * Tulis satu tanggal.
     *
     * @param  array<string, mixed>  $values  isian hari itu (kunci di AttendanceDay::DATA_FIELDS; status_code wajib saat dibuat)
     */
    public function write(
        string $employeeId,
        Carbon|string $date,
        array $values,
        AttendanceSource $source,
        ?AttendanceImportBatch $batch = null,
    ): AttendanceWriteOutcome {
        return $this->writeMany([['employee_id' => $employeeId, 'date' => $date, 'values' => $values]], $source, $batch)[0];
    }

    /** Kosongkan satu tanggal (hapus barisnya). */
    public function clear(
        string $employeeId,
        Carbon|string $date,
        AttendanceSource $source,
        ?AttendanceImportBatch $batch = null,
    ): AttendanceWriteOutcome {
        return $this->writeMany([['employee_id' => $employeeId, 'date' => $date, 'values' => null]], $source, $batch)[0];
    }

    /**
     * Tulis / kosongkan BANYAK tanggal sekaligus. Hasilnya outcome per item, urutan sama dengan $items.
     *
     * @param  list<array{employee_id: string, date: Carbon|string, values: array<string, mixed>|null}>  $items  values null = kosongkan
     * @param  FingerprintConversion|null  $conversion  konversi finger print penulis (hanya untuk sumber finger_print); sumber lain mengosongkan penandanya
     * @return list<AttendanceWriteOutcome>
     */
    public function writeMany(
        array $items,
        AttendanceSource $source,
        ?AttendanceImportBatch $batch = null,
        ?FingerprintConversion $conversion = null,
    ): array {
        if ($items === []) {
            return [];
        }
        $items = array_map(fn (array $item) => [...$item, 'date' => Carbon::parse($item['date'])->toDateString()], $items);

        $lockedPeriods = PayrollPeriod::query()
            ->whereIn('period', array_unique(array_map(fn (array $item) => substr($item['date'], 0, 7), $items)))
            ->where('status', PayrollPeriodStatus::Locked)
            ->pluck('period')
            ->flip();

        return DB::transaction(function () use ($items, $source, $batch, $conversion, $lockedPeriods) {
            $existing = $this->existingDays($items);
            $now = now();
            $userId = auth()->id();
            $outcomes = [];
            $newDays = [];
            $deleteIds = [];
            $references = [];

            foreach ($items as $item) {
                $key = $item['employee_id'].'|'.$item['date'];
                $day = $existing[$key] ?? null;

                if (isset($lockedPeriods[substr($item['date'], 0, 7)])) {
                    $outcomes[] = AttendanceWriteOutcome::Locked;

                    continue;
                }

                // --- Kosongkan ---
                if ($item['values'] === null) {
                    if ($day === null) {
                        $outcomes[] = AttendanceWriteOutcome::Unchanged;
                    } else {
                        if ($day->source !== $source) {
                            $references[] = $this->reference($day, $source, $batch, $conversion, $now, $userId);
                        }
                        $deleteIds[] = $day->id;
                        unset($existing[$key]);
                        $outcomes[] = AttendanceWriteOutcome::Deleted;
                    }

                    continue;
                }

                $values = Arr::only($item['values'], AttendanceDay::DATA_FIELDS);

                // --- Buat baru ---
                if ($day === null) {
                    $new = new AttendanceDay([
                        ...$values,
                        'employee_id' => $item['employee_id'],
                        'date' => $item['date'],
                        'source' => $source,
                        'import_batch_id' => $batch?->id,
                        'fingerprint_conversion_id' => $conversion?->id,
                        'updated_by' => $userId,
                    ]);
                    $new->id = (string) Str::uuid7();
                    $new->created_at = $now;
                    $new->updated_at = $now;
                    $newDays[] = $new->getAttributes();
                    $outcomes[] = AttendanceWriteOutcome::Created;

                    continue;
                }

                // --- Ubah ---
                $day->fill($values);
                $dirty = array_keys($day->getDirty());
                if ($dirty === []) {
                    $outcomes[] = AttendanceWriteOutcome::Unchanged;

                    continue;
                }
                if ($day->getOriginal('source') !== $source && $day->isDirty('status_code')) {
                    $references[] = $this->reference($day, $source, $batch, $conversion, $now, $userId);
                }

                $day->forceFill([
                    'source' => $source,
                    'import_batch_id' => $batch?->id,
                    'fingerprint_conversion_id' => $conversion?->id,
                    'updated_by' => $userId,
                ])->save();
                $outcomes[] = AttendanceWriteOutcome::Updated;
            }

            $this->saveReferences($references);
            foreach (array_chunk($newDays, self::CHUNK) as $chunk) {
                AttendanceDay::query()->insert($chunk);
            }
            foreach (array_chunk($deleteIds, self::CHUNK) as $chunk) {
                AttendanceDay::query()->whereKey($chunk)->delete();
            }
            // INSERT & DELETE massal tidak memicu event model: tandai bulannya untuk cache dashboard.
            if ($newDays !== [] || $deleteIds !== []) {
                foreach (array_unique(array_map(fn (array $item) => substr($item['date'], 0, 7), $items)) as $month) {
                    app(DashboardCache::class)->touchMonth($month);
                }
            }

            if ($source === AttendanceSource::Manual) {
                $this->markFlaggedEventsCorrected($items, $outcomes);
            }

            return $outcomes;
        });
    }

    /**
     * Isi LAMA satu hari (sebelum diganti) sebagai baris attendance_day_references.
     *
     * @return array<string, mixed>
     */
    private function reference(AttendanceDay $day, AttendanceSource $replacedBy, ?AttendanceImportBatch $batch, ?FingerprintConversion $conversion, Carbon $now, ?string $userId): array
    {
        $original = $day->getRawOriginal();

        return [
            'id' => (string) Str::uuid7(),
            'employee_id' => $day->employee_id,
            'date' => $day->getOriginal('date')->toDateString(),
            'source' => $original['source'],
            'status_code' => $original['status_code'],
            'values' => json_encode(Arr::only($original, AttendanceDay::DATA_FIELDS)),
            'recorded_by' => $original['updated_by'] ?? null,
            'recorded_at' => $original['updated_at'] ?? null,
            'import_batch_id' => $original['import_batch_id'] ?? null,
            'fingerprint_conversion_id' => $original['fingerprint_conversion_id'] ?? null,
            'replaced_by_source' => $replacedBy->value,
            'replaced_by_import_batch_id' => $batch?->id,
            'replaced_by_conversion_id' => $conversion?->id,
            'replaced_by' => $userId,
            'replaced_at' => $now,
        ];
    }

    /**
     * Simpan referensi; referensi lama dengan karyawan + tanggal + sumber yang sama ditimpa.
     *
     * @param  list<array<string, mixed>>  $references
     */
    private function saveReferences(array $references): void
    {
        $unique = [];
        foreach ($references as $reference) {
            $unique[$reference['employee_id'].'|'.$reference['date'].'|'.$reference['source']] = $reference;
        }

        foreach (array_chunk(array_values($unique), self::CHUNK) as $chunk) {
            AttendanceDayReference::query()
                ->where(function ($query) use ($chunk) {
                    foreach ($chunk as $reference) {
                        $query->orWhere(fn ($same) => $same->where('employee_id', $reference['employee_id'])
                            ->where('date', '>=', $reference['date'])
                            ->where('date', '<', Carbon::parse($reference['date'])->addDay()->toDateString())
                            ->where('source', $reference['source']));
                    }
                })
                ->delete();
            AttendanceDayReference::query()->insert($chunk);
        }
    }

    /**
     * Koreksi manual Admin SDM pada hari yang punya absen mobile bertanda (belum ditinjau) → tinjauan absen itu otomatis
     * "corrected" (Absen Bertanda, Bagian C).
     *
     * @param  list<array{employee_id: string, date: string}>  $items
     * @param  list<AttendanceWriteOutcome>  $outcomes
     */
    private function markFlaggedEventsCorrected(array $items, array $outcomes): void
    {
        $changed = [AttendanceWriteOutcome::Created, AttendanceWriteOutcome::Updated, AttendanceWriteOutcome::Deleted];
        $byEmployee = [];
        foreach ($items as $index => $item) {
            if (in_array($outcomes[$index] ?? null, $changed, true)) {
                $byEmployee[$item['employee_id']][] = $item['date'];
            }
        }

        foreach ($byEmployee as $employeeId => $dates) {
            AttendanceEventReview::query()
                ->where('status', AttendanceReviewStatus::Pending)
                ->whereIn('attendance_event_id', AttendanceEvent::query()
                    ->where('employee_id', $employeeId)
                    ->whereIn('work_date', $dates)
                    ->select('id'))
                ->update(['status' => AttendanceReviewStatus::Corrected, 'updated_at' => now()]);
        }
    }

    /**
     * Hari yang sudah tersimpan untuk item-item itu, dikunci dengan "id karyawan|tanggal".
     *
     * @return array<string, AttendanceDay>
     */
    private function existingDays(array $items): array
    {
        $dates = array_column($items, 'date');
        $days = [];

        foreach (array_chunk(array_values(array_unique(array_column($items, 'employee_id'))), self::CHUNK) as $employeeIds) {
            AttendanceDay::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('date', '>=', min($dates))
                ->where('date', '<', Carbon::parse(max($dates))->addDay()->toDateString())
                ->lockForUpdate()
                ->get()
                ->each(function (AttendanceDay $day) use (&$days) {
                    $days[$day->employee_id.'|'.$day->date->toDateString()] = $day;
                });
        }

        return $days;
    }
}
