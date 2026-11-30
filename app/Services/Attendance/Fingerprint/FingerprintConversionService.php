<?php

namespace App\Services\Attendance\Fingerprint;

use App\Enums\FingerprintConversionStatus;
use App\Enums\FingerprintEmployeeGroup;
use App\Models\FingerprintConversion;
use App\Models\FingerprintConversionScan;
use App\Services\Attendance\AttendancePeriod;
use App\Support\FingerprintConversionException;
use App\Support\SubUnitAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Unggah file mesin -> konversi berstatus DRAF (isi file disimpan sekali di fingerprint_conversion_scans), ganti file
 * draf, akses, dan file asli. Pencocokan: FingerprintMatcher; pratinjau: FingerprintPreview; terapkan:
 * FingerprintApplyService.
 *
 * Cakupan: Admin Sub Unit hanya melihat konversi sub unitnya (sub_unit_id = sub unit akun) dan karyawan dikelolanya;
 * Superadmin melihat semua, dan boleh membatasi konversi ke satu sub unit (penempatan karyawan).
 */
class FingerprintConversionService
{
    /** Folder file asli di disk berkas (config hr.file_disk). */
    private const FOLDER = 'fingerprint-conversions';

    private const CHUNK = 500;

    public function __construct(private FingerprintFileReader $reader, private SubUnitAccess $access) {}

    public function create(
        UploadedFile $file,
        AttendancePeriod $period,
        FingerprintEmployeeGroup $category,
        ?string $subUnitId,
        ?string $replaceConversionId,
    ): FingerprintConversion {
        self::ensurePeriodNotLocked($period);
        $replaced = $replaceConversionId === null ? null : $this->replaceable($replaceConversionId, $period, $category);

        $content = $this->reader->read($file->getRealPath());
        if ($content->month() !== $period->period) {
            $month = $content->month();
            $label = $month === null
                ? 'rentang '.$content->periodStart->format('d/m/Y').' – '.$content->periodEnd->format('d/m/Y')
                : 'periode '.(new AttendancePeriod($month))->label();

            throw new FingerprintConversionException(
                "File ini untuk {$label}, bukan {$period->label()}. Pilih periode yang sesuai atau unggah file periode {$period->label()}.",
                FingerprintConversionException::PERIOD_MISMATCH,
                filePeriod: $month,
            );
        }

        $id = (string) Str::uuid7();
        $extension = strtolower($file->getClientOriginalExtension()) ?: 'xlsx';
        $path = $file->storeAs(self::FOLDER, $id.'.'.$extension, self::disk());

        try {
            return DB::transaction(function () use ($id, $file, $path, $period, $category, $subUnitId, $content, $replaced) {
                if ($replaced !== null) {
                    $this->deleteDraft($replaced);
                }

                $conversion = new FingerprintConversion([
                    'period' => $period->period,
                    'employee_category' => $category,
                    'sub_unit_id' => $this->access->isLimited() ? $this->access->subUnitId : $subUnitId,
                    'status' => FingerprintConversionStatus::Draft,
                    'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'file_size' => (int) $file->getSize(),
                    'file_path' => $path,
                    'file_period_start' => $content->periodStart,
                    'file_period_end' => $content->periodEnd,
                    'printed_at' => $content->printedAt,
                    'machine_id_count' => count($content->rows),
                    'ids_with_scan' => $content->idsWithScan(),
                    'total_scans' => $content->totalScans(),
                    'created_by' => auth()->id(),
                ]);
                $conversion->id = $id;
                $conversion->save();

                $rows = array_map(fn (array $row) => [
                    'id' => (string) Str::uuid7(),
                    'fingerprint_conversion_id' => $id,
                    'row_number' => $row['row_number'],
                    'machine_id' => $row['machine_id'],
                    'machine_name' => $row['machine_name'],
                    'scans' => json_encode((object) $row['scans']),
                ], $content->rows);
                foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                    FingerprintConversionScan::query()->insert($chunk);
                }

                return $conversion;
            });
        } catch (\Throwable $exception) {
            Storage::disk(self::disk())->delete($path);

            throw $exception;
        }
    }

    /** 403 kalau konversi di luar cakupan akun (Admin Sub Unit: hanya konversi sub unitnya). */
    public function ensureAccessible(FingerprintConversion $conversion): void
    {
        if ($this->access->isLimited() && $conversion->sub_unit_id !== $this->access->subUnitId) {
            SubUnitAccess::deny();
        }
    }

    /** Hapus draf beserta isi & file aslinya (dipakai "Ganti File"). */
    public function deleteDraft(FingerprintConversion $conversion): void
    {
        $path = $conversion->file_path;
        $conversion->delete();
        DB::afterCommit(fn () => Storage::disk(self::disk())->delete($path));
    }

    public static function disk(): string
    {
        return (string) config('hr.file_disk', 'local');
    }

    /** 422 period_locked kalau periode upah sudah dikunci. */
    public static function ensurePeriodNotLocked(AttendancePeriod $period): void
    {
        if ($period->isLocked()) {
            throw new FingerprintConversionException(
                AttendancePeriod::lockedMessage($period),
                FingerprintConversionException::PERIOD_LOCKED,
                field: 'period',
            );
        }
    }

    /** Draf yang boleh diganti: status draf, periode + kategori sama, dalam cakupan akun. Selain itu 422 invalid_replace. */
    private function replaceable(string $id, AttendancePeriod $period, FingerprintEmployeeGroup $category): FingerprintConversion
    {
        $conversion = FingerprintConversion::query()->find($id);
        $valid = $conversion !== null
            && $conversion->status === FingerprintConversionStatus::Draft
            && $conversion->period === $period->period
            && $conversion->employee_category === $category
            && (! $this->access->isLimited() || $conversion->sub_unit_id === $this->access->subUnitId);

        if (! $valid) {
            throw new FingerprintConversionException(
                'Draf yang akan diganti tidak ditemukan, sudah diterapkan, atau berbeda periode / kelompok.',
                FingerprintConversionException::INVALID_REPLACE,
                field: 'replace_conversion_id',
            );
        }

        return $conversion;
    }
}
