<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceReviewStatus;
use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Enums\PayrollPeriodStatus;
use App\Models\AttendanceDay;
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
 * SATU-SATUNYA pintu untuk menulis absensi harian (attendance_days) — dipakai impor Excel, koreksi admin,
 * dan (nanti) pengolah scan aplikasi mobile. Aturannya, berurutan:
 *
 *   1. Periode upah tanggal itu DIKUNCI           -> tidak diubah                          (Dikunci)
 *   2. Belum ada data hari itu                     -> dibuat                                (Dibuat)
 *   3. Isinya sama dengan yang tersimpan           -> tidak diubah                          (Tidak Berubah)
 *   4. Sumber baru KALAH prioritas dari sumber lama
 *      (manual > mobile > import_excel)            -> TIDAK ditimpa, dilaporkan sebagai     (Konflik)
 *   5. Selain itu                                  -> diubah, sumber hari itu ikut berganti (Diubah)
 *
 * MENGOSONGKAN satu hari (sel kosong = tidak masuk) memakai aturan yang sama: barisnya dihapus (Dihapus);
 * hari yang memang belum ada = Tidak Berubah.
 *
 * Hanya data TERAKHIR yang disimpan (tanpa riwayat perubahan): source, import_batch_id, fingerprint_conversion_id,
 * updated_by, updated_at.
 * Penyimpan terakhir yang berlaku. Konflik tidak disimpan di sini; pemanggil (mis. impor Excel) yang mencatatnya.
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
                    } elseif ($source->priority() < $day->source->priority()) {
                        $outcomes[] = AttendanceWriteOutcome::Conflict;
                    } else {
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
                if ($source->priority() < $day->getOriginal('source')->priority()) {
                    $day->discardChanges();
                    $outcomes[] = AttendanceWriteOutcome::Conflict;

                    continue;
                }

                $day->forceFill([
                    'source' => $source,
                    'import_batch_id' => $batch?->id,
                    'fingerprint_conversion_id' => $conversion?->id,
                    'updated_by' => $userId,
                ])->save();
                $outcomes[] = AttendanceWriteOutcome::Updated;
            }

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
