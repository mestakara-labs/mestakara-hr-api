<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceImportType;
use App\Enums\AttendanceSource;
use App\Enums\AttendanceWriteOutcome;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\EmployeeCategory;
use App\Enums\ImportBatchStatus;
use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use App\Models\AttendanceDay;
use App\Models\AttendanceImportBatch;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\OvertimeEntry;
use App\Services\Audit\AuditLogger;
use App\Support\ApiResponse;
use App\Support\SubUnitAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * UNGGAH ABSENSI per jenis (daftar hadir, lembur reguler, lembur DW) dan per KATEGORI KARYAWAN (Casual / Daily
 * Worker). Setiap langkah hanya menyentuh karyawan kategori itu; data kategori lain tidak tersentuh.
 *
 *   template()  file .xlsx berisi data tersimpan periode itu (karyawan kategori itu saja)
 *   preview()   baca & periksa file, TIDAK menyimpan
 *   store()     simpan kalau tidak ada baris salah (422 kalau ada, juga kalau periode dikunci):
 *               batch lama jenis & kategori itu -> "diganti", batch baru -> "aktif", lalu
 *               daftar hadir: setiap tanggal ditulis / dikosongkan lewat AttendanceDayService (sumber import_excel)
 *               lembur:       lembur jenis itu bersumber import_excel milik karyawan kategori itu di periode itu
 *                             diganti isi file; lembur jenis itu dari mobile / manual milik karyawan yang ADA di file
 *                             ditandai diganti (referensi, lihat OvertimeImportChecker)
 *               Isi file MENGGANTI data sumber apa pun untuk karyawan di file; data lama jadi referensi
 *               (replaced_count). attendance_import_conflicts tidak diisi lagi.
 */
class AttendanceImportService
{
    public function __construct(
        private AttendanceEmployees $attendanceEmployees,
        private AttendanceListImportReader $listReader,
        private AttendanceListImportChecker $listChecker,
        private OvertimeImportReader $overtimeReader,
        private OvertimeImportChecker $overtimeChecker,
        private AttendanceListTemplateWorkbook $listWorkbook,
        private OvertimeTemplateWorkbook $overtimeWorkbook,
        private AttendanceDayService $dayService,
        private SubUnitAccess $access,
    ) {}

    // -------------------------------------------------------------------------
    // Template
    // -------------------------------------------------------------------------

    /** Tulis template ke file sementara; hasilnya path file. */
    public function template(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category): string
    {
        $employees = $this->attendanceEmployees->forPeriod($period, $category);

        if ($type === AttendanceImportType::AttendanceList) {
            $codes = [];
            // Admin Sub Unit: tanggal ketika karyawan bertugas di sub unit lain dibiarkan kosong.
            $this->daysOf($period)->whereIn('employee_id', $employees->keys())->each(function (AttendanceDay $day) use (&$codes, $employees) {
                if ($employees->get($day->employee_id)->canAccessOn($day->date->toDateString())) {
                    $codes[$day->employee_id][$day->date->toDateString()] = $day->status_code->value;
                }
            });
            $holidays = Holiday::query()
                ->where('date', '>=', $period->start()->toDateString())
                ->where('date', '<', $period->end()->addDay()->toDateString())
                ->get()
                ->mapWithKeys(fn (Holiday $holiday) => [$holiday->date->toDateString() => $holiday->name])
                ->all();

            return $this->listWorkbook->write($period, $category, $employees, $codes, $holidays);
        }

        $entries = $this->overtimeOf($period, OvertimeImportChecker::overtimeType($type))
            ->whereIn('employee_id', $employees->keys())
            ->filter(fn (OvertimeEntry $entry) => $employees->get($entry->employee_id)->canAccessOn($entry->date->toDateString()))
            ->load('employee')
            ->sortBy(fn (OvertimeEntry $entry) => [$entry->date->toDateString(), $entry->employee->name, $entry->start_time])
            ->values();

        return $this->overtimeWorkbook->write($period, $type, $category, $employees, $entries);
    }

    /**
     * Jumlah data tersimpan per jenis pada periode itu milik karyawan kategori itu, dari SEMUA sumber:
     * daftar_hadir = jumlah karyawan yang punya kode; lembur = jumlah baris lembur jenis itu.
     *
     * @return array<string, int> [jenis unggahan => jumlah]
     */
    public function entryCounts(AttendancePeriod $period, EmployeeCategory $category): array
    {
        $from = $period->start()->toDateString();
        $to = $period->end()->addDay()->toDateString();
        // Admin Sub Unit: hanya karyawan yang bertugas di sub unitnya dalam periode itu.
        $ofCategory = fn ($query) => $query->whereIn('employee_id', $this->access
            ->scopeEmployeesBetween(Employee::query(), $period->start(), $period->end())
            ->select('id')
            ->whereIn('employment_status', $category->employmentStatusValues()));
        $overtime = OvertimeEntry::query()
            ->where('date', '>=', $from)
            ->where('date', '<', $to)
            ->where($ofCategory)
            ->selectRaw('overtime_type, count(*) as total')
            ->groupBy('overtime_type')
            ->toBase()
            ->pluck('total', 'overtime_type');

        $counts = [
            AttendanceImportType::AttendanceList->value => AttendanceDay::query()->where('date', '>=', $from)->where('date', '<', $to)->where($ofCategory)->distinct()->count('employee_id'),
            AttendanceImportType::RegularOvertime->value => (int) ($overtime[OvertimeType::Regular->value] ?? 0),
            AttendanceImportType::DailyWorkerOvertime->value => (int) ($overtime[OvertimeType::DailyWorker->value] ?? 0),
        ];

        return array_intersect_key($counts, array_flip(array_map(fn (AttendanceImportType $type) => $type->value, $category->importTypes())));
    }

    /** Mis. "Template Daftar Hadir Karyawan Daily Worker - Oktober 2026.xlsx". */
    public function templateFileName(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category): string
    {
        return 'Template '.ImportWorkbook::typeLabel($type).' '.$category->label().' - '.$period->label().'.xlsx';
    }

    // -------------------------------------------------------------------------
    // Pratinjau & simpan
    // -------------------------------------------------------------------------

    /** Hasil pemeriksaan untuk front end: { summary, rows }. */
    public function preview(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, UploadedFile $file): array
    {
        $period->ensureNotLocked();
        $result = $this->check($period, $type, $category, $file);

        return ['summary' => $result['summary'], 'rows' => $result['rows']];
    }

    /**
     * Simpan unggahan. Hasilnya batch baru + ringkasan { created, updated, deleted, unchanged, replaced }.
     *
     * @return array{batch: AttendanceImportBatch, summary: array<string, int>}
     */
    public function store(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, UploadedFile $file): array
    {
        $period->ensureNotLocked();
        $result = $this->check($period, $type, $category, $file);
        $this->rejectInvalidRows($result['rows']);

        return DB::transaction(function () use ($period, $type, $category, $file, $result) {
            // Admin Sub Unit hanya mengganti batch sub unitnya; Admin SDM (seluruh karyawan) mengganti semua batch.
            AttendanceImportBatch::query()
                ->where('period', $period->period)
                ->where('import_type', $type)
                ->where('employee_category', $category)
                ->where('status', ImportBatchStatus::Active)
                ->when($this->access->isLimited(), fn ($query) => $query->where('sub_unit_id', $this->access->subUnitId))
                ->update(['status' => ImportBatchStatus::Replaced]);

            $batch = AttendanceImportBatch::create([
                'period' => $period->period,
                'import_type' => $type,
                'employee_category' => $category,
                'sub_unit_id' => $this->access->subUnitId,
                'file_name' => $file->getClientOriginalName(),
                'uploaded_by' => auth()->id(),
                'total_rows' => $result['summary']['total_rows'],
                'status' => ImportBatchStatus::Active,
            ]);

            $counts = $type === AttendanceImportType::AttendanceList
                ? $this->applyAttendanceList($batch, $result)
                : $this->applyOvertime($batch, $period, $type, $category, $result);

            $this->audit($batch, $period, $result['rows'], $counts);

            $batch->update([
                'created_count' => $counts['created'],
                'updated_count' => $counts['updated'],
                'deleted_count' => $counts['deleted'],
                'skipped_count' => $counts['unchanged'],
                'replaced_count' => $counts['replaced'],
            ]);

            return [
                'batch' => $batch->fresh('uploader'),
                'summary' => $counts,
            ];
        });
    }

    /**
     * Satu entri log audit ringkas per unggahan (bukan per sel), mis. "Unggah Daftar Hadir Casual Oktober 2026"
     * dengan isian diproses / ditolak / dibuat / diubah / dihapus / diganti.
     *
     * @param  array<string, int>  $counts
     */
    private function audit(AttendanceImportBatch $batch, AttendancePeriod $period, array $rows, array $counts): void
    {
        $rejected = count(array_filter($rows, fn (array $row) => $row['status'] === 'salah'));
        $summary = [
            'baris_diproses' => count($rows) - $rejected,
            'baris_ditolak' => $rejected,
            'dibuat' => $counts['created'],
            'diubah' => $counts['updated'],
            'dihapus' => $counts['deleted'],
            'diganti' => $counts['replaced'],
        ];

        AuditLogger::record(
            AuditAction::Uploaded,
            AuditEntity::AttendanceUpload,
            $batch->id,
            "Unggah {$batch->import_type->label()} {$batch->employee_category->label()} {$period->label()} ({$batch->file_name})",
            array_map(fn (string $field, int $value) => AuditLogger::change($field, null, $value), array_keys($summary), $summary),
        );
    }

    private function check(AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, UploadedFile $file): array
    {
        return $type === AttendanceImportType::AttendanceList
            ? $this->listChecker->check($period, $category, $this->listReader->rows($file, $period))
            : $this->overtimeChecker->check($period, $type, $category, $this->overtimeReader->rows($file, $period, $type, $category));
    }

    /**
     * Tolak simpan (422) kalau masih ada baris salah: errors["rows.<baris>"] = ["Kolom: pesan", …].
     * Baris karyawan sub unit lain (Admin Sub Unit) tidak dihitung: baris itu dilewati, sisanya tetap disimpan.
     */
    private function rejectInvalidRows(array $rows): void
    {
        $errors = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'salah' && ! OutsideSubUnit::isOnlyReason($row)) {
                $errors['rows.'.$row['row']] = array_map(fn (array $error) => "{$error['column']}: {$error['message']}", $row['errors']);
            }
        }

        if ($errors !== []) {
            throw new HttpResponseException(ApiResponse::error(
                'Masih ada '.count($errors).' baris yang salah. Perbaiki file lalu unggah kembali.',
                422,
                $errors,
            ));
        }
    }

    /**
     * Tulis rencana perubahan lewat AttendanceDayService (sumber import_excel, data terakhir berlaku). Data sumber lain
     * yang diganti disimpan sebagai referensi oleh AttendanceDayService.
     *
     * @return array{created: int, updated: int, deleted: int, unchanged: int, replaced: int}
     */
    private function applyAttendanceList(AttendanceImportBatch $batch, array $result): array
    {
        $counts = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => $result['unchanged'], 'replaced' => $result['replacements']];

        $items = array_map(fn (array $change) => [
            'employee_id' => $change['employee_id'],
            'date' => $change['date'],
            'values' => $change['code'] === null ? null : ['status_code' => $change['code']],
        ], $result['changes']);

        foreach ($this->dayService->writeMany($items, AttendanceSource::ImportExcel, $batch) as $outcome) {
            match ($outcome) {
                AttendanceWriteOutcome::Created => $counts['created']++,
                AttendanceWriteOutcome::Updated => $counts['updated']++,
                AttendanceWriteOutcome::Deleted => $counts['deleted']++,
                default => $counts['unchanged']++,
            };
        }

        return $counts;
    }

    /** @return array{created: int, updated: int, deleted: int, unchanged: int, replaced: int} */
    private function applyOvertime(AttendanceImportBatch $batch, AttendancePeriod $period, AttendanceImportType $type, EmployeeCategory $category, array $result): array
    {
        $overtimeType = OvertimeImportChecker::overtimeType($type);

        // Lembur jenis ini dari Excel sebelumnya (dan untuk Lembur DW: juga rekomendasi sistem) diganti seluruhnya untuk
        // SEMUA karyawan KATEGORI ITU, termasuk yang tidak ada di file (dihapus). Kategori lain tidak disentuh.
        $replacedSources = OvertimeImportChecker::replacedSources($overtimeType);
        $categoryIds = Employee::query()->whereIn('employment_status', $category->employmentStatusValues())->pluck('id')->flip();
        // Admin Sub Unit: hanya lembur karyawan sub unitnya pada tanggal bertugas di sana.
        $canAccess = $this->attendanceEmployees->accessChecker($period);
        $deleted = $this->overtimeOf($period, $overtimeType)
            ->filter(fn (OvertimeEntry $entry) => in_array($entry->source, $replacedSources, true)
                && $categoryIds->has($entry->employee_id)
                && $canAccess($entry->employee_id, $entry->date->toDateString()))
            ->each(fn (OvertimeEntry $entry) => $entry->delete())
            ->count();

        // Lembur manual / mobile jenis ini milik karyawan di file: diganti (referensi), tidak dihapus.
        OvertimeEntry::query()->whereKey($result['replaced_entry_ids'])->get()
            ->each(fn (OvertimeEntry $entry) => $entry->markReplaced(OvertimeSource::ImportExcel, $batch));

        foreach ($result['entries'] as $entry) {
            OvertimeEntry::create([
                ...$entry,
                'duration_minutes' => OvertimeRules::minutes($entry['start_time'], $entry['end_time']),
                'overtime_type' => $overtimeType,
                'source' => OvertimeSource::ImportExcel,
                'import_batch_id' => $batch->id,
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]);
        }

        // unchanged = baris file yang sama persis dengan lembur manual / mobile tersimpan (dilewati, lihat OvertimeImportChecker).
        return ['created' => count($result['entries']), 'updated' => 0, 'deleted' => $deleted, 'unchanged' => $result['summary']['unchanged'], 'replaced' => $result['replacements']];
    }

    /** @return Collection<int, AttendanceDay> */
    private function daysOf(AttendancePeriod $period): Collection
    {
        return AttendanceDay::query()
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get();
    }

    /** @return Collection<int, OvertimeEntry> */
    private function overtimeOf(AttendancePeriod $period, OvertimeType $type): Collection
    {
        return OvertimeEntry::query()
            ->where('overtime_type', $type)
            ->where('date', '>=', $period->start()->toDateString())
            ->where('date', '<', $period->end()->addDay()->toDateString())
            ->get();
    }
}
