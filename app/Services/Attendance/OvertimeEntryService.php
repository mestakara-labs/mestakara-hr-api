<?php

namespace App\Services\Attendance;

use App\Enums\EmployeeCategory;
use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\OvertimeEntry;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * UBAH LEMBUR PER BARIS oleh admin (Lembur Reguler & Lembur DW). Hasilnya selalu bersumber "manual" — baris
 * Excel / rekomendasi yang diubah ikut menjadi manual, jadi tidak lagi terhapus oleh unggahan / rekomendasi.
 *
 *   422  periode dikunci; karyawan bukan Casual/DW atau tidak aktif pada tanggal itu; Lembur DW untuk karyawan Daily
 *        Worker (Lembur DW hanya untuk Casual); tanggal di luar periode;
 *        durasi 0; tumpang tindih dengan lembur JENIS LAIN karyawan itu, atau dengan lembur jenis sama dari SUMBER
 *        SAMA (admin mengubah baris itu sendiri); tanggal berkode I/S/M/C
 *   GANTI tumpang tindih dengan lembur jenis sama dari SUMBER LAIN (data terakhir berlaku, 1 Des 2026): lembur lama
 *        ditandai diganti (referensi, OvertimeEntry::markReplaced) dan dikeluarkan dari semua hitungan
 *   peringatan (tidak menolak, terlihat di `warnings` baris): melebihi batas jam per hari / minggu; tanggal L / kosong
 *
 *   403  Admin Sub Unit: karyawan tidak bertugas di sub unitnya pada tanggal itu (lihat SubUnitAccess)
 *
 * Hanya data TERAKHIR yang disimpan (tanpa riwayat perubahan): source, updated_by, updated_at.
 */
class OvertimeEntryService
{
    public function __construct(private AttendanceEmployees $attendanceEmployees, private SubUnitAccess $access) {}

    /**
     * @param  array{employee_id: string, overtime_type: string, date: string, start_time: string, end_time: string, description: string}  $input
     * @param  OvertimeSource  $source  manual (admin) atau mobile (persetujuan lembur aplikasi)
     */
    public function create(AttendancePeriod $period, array $input, OvertimeSource $source = OvertimeSource::Manual): OvertimeEntry
    {
        $employee = Employee::findOrFail($input['employee_id']);
        if (! $period->contains($input['date'])) {
            throw ValidationException::withMessages(['date' => 'Tanggal di luar periode '.$period->label()]);
        }
        $this->access->ensureEmployeeOn($employee, $input['date']);
        $replaced = $this->validate($employee, $input, null, $source);

        return DB::transaction(function () use ($input, $source, $replaced) {
            $entry = OvertimeEntry::create([
                'employee_id' => $input['employee_id'],
                'date' => $input['date'],
                'start_time' => $input['start_time'],
                'end_time' => $input['end_time'],
                'duration_minutes' => OvertimeRules::minutes($input['start_time'], $input['end_time']),
                'overtime_type' => $input['overtime_type'],
                'description' => $input['description'],
                'source' => $source,
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]);
            $replaced->each(fn (OvertimeEntry $old) => $old->markReplaced($source, byEntry: $entry));

            return $entry;
        });
    }

    /** @param  array{date: string, start_time: string, end_time: string, description: string}  $input */
    public function update(OvertimeEntry $entry, array $input): OvertimeEntry
    {
        $this->access->ensureEmployeeOn($entry->employee_id, $entry->date);
        $this->access->ensureEmployeeOn($entry->employee_id, $input['date']);
        $this->ensureNotLocked(new AttendancePeriod($entry->date->format('Y-m')));
        $replaced = $this->validate($entry->employee, [...$input, 'overtime_type' => $entry->overtime_type->value], $entry, OvertimeSource::Manual);

        DB::transaction(function () use ($entry, $input, $replaced) {
            $replaced->each(fn (OvertimeEntry $old) => $old->markReplaced(OvertimeSource::Manual, byEntry: $entry));
            $entry->update([
                'date' => $input['date'],
                'start_time' => $input['start_time'],
                'end_time' => $input['end_time'],
                'duration_minutes' => OvertimeRules::minutes($input['start_time'], $input['end_time']),
                'description' => $input['description'],
                'source' => OvertimeSource::Manual,
                'import_batch_id' => null,
                'updated_by' => auth()->id(),
            ]);
        });

        return $entry->refresh();
    }

    public function delete(OvertimeEntry $entry): void
    {
        $this->access->ensureEmployeeOn($entry->employee_id, $entry->date);
        $this->ensureNotLocked(new AttendancePeriod($entry->date->format('Y-m')));

        $entry->delete();
    }

    /**
     * Aturan yang menolak (422). $current = baris yang sedang diubah (dikecualikan dari tumpang tindih).
     * Hasilnya lembur jenis sama dari sumber lain yang tumpang tindih: diganti oleh penyimpanan ini.
     *
     * @return Collection<int, OvertimeEntry>
     */
    private function validate(Employee $employee, array $input, ?OvertimeEntry $current, OvertimeSource $source): Collection
    {
        $period = new AttendancePeriod(substr($input['date'], 0, 7));
        $this->ensureNotLocked($period);

        if (! $employee->hasDailyWage()) {
            throw ValidationException::withMessages(['employee_id' => 'Lembur hanya untuk karyawan Casual & Daily Worker']);
        }
        if ($input['overtime_type'] === OvertimeType::DailyWorker->value && ! EmployeeCategory::of($employee)->allowsDw()) {
            throw ValidationException::withMessages(['employee_id' => EmployeeCategory::DW_ONLY_CASUAL_MESSAGE]);
        }
        if (! $this->attendanceEmployees->one($employee, $period)->isActiveOn($input['date'])) {
            throw ValidationException::withMessages(['date' => 'Karyawan tidak aktif pada tanggal '.Carbon::parse($input['date'])->format('d/m/Y')]);
        }
        if ($input['start_time'] === $input['end_time']) {
            throw ValidationException::withMessages(['end_time' => 'Durasi lembur 0 (jam mulai sama dengan jam selesai)']);
        }

        $others = OvertimeEntry::query()
            ->where('employee_id', $employee->id)
            ->whereDate('date', $input['date'])
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current->id))
            ->get();
        $replaced = new Collection;
        foreach ($others as $other) {
            $otherArray = DwPeriodData::entryArray($other);
            if (! OvertimeRules::overlaps($input, $otherArray)) {
                continue;
            }
            // Persetujuan lembur mobile juga mengganti lembur mobile lama (pengajuan terakhir yang disetujui berlaku).
            if ($other->overtime_type->value === $input['overtime_type'] && ($other->source !== $source || $source === OvertimeSource::Mobile)) {
                $replaced->push($other);

                continue;
            }
            $label = $other->overtime_type === OvertimeType::DailyWorker ? 'Lembur DW' : 'Lembur Reguler';
            throw ValidationException::withMessages(['start_time' => "Tumpang tindih dengan {$label} ".OvertimeRules::label($otherArray)]);
        }

        $code = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $input['date'])->first()?->status_code->value;
        if ($error = OvertimeRules::dayCodeError($code)) {
            throw ValidationException::withMessages(['date' => $error]);
        }

        return $replaced;
    }

    private function ensureNotLocked(AttendancePeriod $period): void
    {
        $period->ensureNotLocked();
    }
}
