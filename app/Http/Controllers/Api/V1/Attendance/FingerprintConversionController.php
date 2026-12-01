<?php

namespace App\Http\Controllers\Api\V1\Attendance;

use App\Enums\AttendanceCode;
use App\Enums\AttendanceSource;
use App\Enums\FingerprintConversionStatus;
use App\Enums\FingerprintEmployeeGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\FingerprintConversionPeriodRequest;
use App\Http\Requests\Attendance\FingerprintConversionStoreRequest;
use App\Http\Requests\Attendance\FingerprintExportRequest;
use App\Http\Requests\Attendance\FingerprintPreviewRequest;
use App\Http\Requests\Attendance\FingerprintSuggestionRequest;
use App\Http\Resources\Attendance\FingerprintConversionResource;
use App\Models\AttendanceDay;
use App\Models\FingerprintConversion;
use App\Services\Attendance\AttendanceEmployees;
use App\Services\Attendance\AttendancePeriod;
use App\Services\Attendance\Fingerprint\FingerprintApplyService;
use App\Services\Attendance\Fingerprint\FingerprintConversionService;
use App\Services\Attendance\Fingerprint\FingerprintExport;
use App\Services\Attendance\Fingerprint\FingerprintMatcher;
use App\Services\Attendance\Fingerprint\FingerprintPreview;
use App\Services\Attendance\Fingerprint\FingerprintSampleWorkbook;
use App\Services\Attendance\Fingerprint\MachineIdMappingService;
use App\Services\Attendance\PeriodEmployee;
use App\Support\ApiResponse;
use App\Support\SubUnitAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * KONVERSI FINGER PRINT -> Daftar Hadir (Kehadiran › Konversi Finger Print). Semua di can:absensi.kelola.
 *
 *   GET  /fingerprint-conversions                     riwayat + KPI per periode & kategori
 *   GET  /fingerprint-conversions/sample-file         contoh file "Daftar Catatan" sintetis
 *   POST /fingerprint-conversions                     unggah file mesin -> draf
 *   GET  /fingerprint-conversions/{id}                detail (+ raw_preview, apply_result)
 *   GET  /fingerprint-conversions/{id}/matches        hasil pencocokan per ID mesin
 *   GET  /fingerprint-conversions/{id}/suggestions    saran karyawan untuk satu ID mesin
 *   GET  /fingerprint-conversions/{id}/preview        pratinjau Daftar Hadir (dihitung ulang setiap dibuka)
 *   POST /fingerprint-conversions/{id}/apply          terapkan ke Daftar Hadir
 *   POST /fingerprint-conversions/{id}/cancel-apply   batalkan penerapan
 *   GET  /fingerprint-conversions/{id}/export         Excel template Daftar Hadir hasil konversi
 *   GET  /fingerprint-conversions/{id}/original-file  file asli
 */
class FingerprintConversionController extends Controller
{
    private const PER_PAGE = 20;

    /** Jumlah tanggal & ID mesin di raw_preview. */
    private const RAW_PREVIEW_DATES = 5;

    private const RAW_PREVIEW_ROWS = 20;

    public function __construct(
        private FingerprintConversionService $conversions,
        private FingerprintMatcher $matcher,
        private SubUnitAccess $access,
        private AttendanceEmployees $attendanceEmployees,
        private FingerprintPreview $preview,
    ) {}

    /**
     * Riwayat konversi
     *
     * Tanpa `employee_category` = semua kelompok (casual, daily_worker, all). KPI:
     *   employees_filled, k_days   dari Daftar Hadir bersumber finger_print di periode (tidak dobel antarkonversi)
     *   active_employees           karyawan aktif kelompok itu di periode dalam cakupan akun
     *   mobile_only, unknown_ids, name_mismatches  dijumlahkan dari konversi yang berlaku tiap kelompok + sub unit
     *                              (diterapkan, atau draf terbaru bila belum ada yang diterapkan)
     */
    public function index(FingerprintConversionPeriodRequest $request): JsonResponse
    {
        $period = $request->period();
        $group = $request->optionalGroup();
        $page = (int) $request->validated('page', 1);

        $all = FingerprintConversion::query()
            ->with(['subUnit', 'creator', 'applier'])
            ->where('period', $period->period)
            ->when($group !== null, fn ($query) => $query->where('employee_category', $group))
            ->when($this->access->isLimited(), fn ($query) => $query->where('sub_unit_id', $this->access->subUnitId))
            ->latest()
            ->orderByDesc('id')
            ->get();

        $actionCounts = $all
            ->filter(fn (FingerprintConversion $conversion) => $conversion->status === FingerprintConversionStatus::Draft)
            ->mapWithKeys(fn (FingerprintConversion $conversion) => [$conversion->id => $this->matcher->match($conversion)->actionCount()]);

        $kpi = [
            'conversions' => $all->count(),
            'applied' => $all->where('status', FingerprintConversionStatus::Applied)->count(),
            'drafts' => $all->where('status', FingerprintConversionStatus::Draft)->count(),
            ...$this->fingerprintDays($period, $group ?? FingerprintEmployeeGroup::All),
            'active_employees' => $this->attendanceEmployees->forPeriod($period, ($group ?? FingerprintEmployeeGroup::All)->category())->count(),
            'mobile_only' => 0,
            'needs_action' => $actionCounts->filter(fn (int $count) => $count > 0)->count(),
            'unknown_ids' => 0,
            'name_mismatches' => 0,
        ];
        $groups = $all->groupBy(fn (FingerprintConversion $conversion) => $conversion->employee_category->value.'|'.$conversion->sub_unit_id);
        foreach ($groups as $group) {
            $applied = $group->first(fn (FingerprintConversion $conversion) => $conversion->status === FingerprintConversionStatus::Applied);
            $current = $applied ?? $group->first(fn (FingerprintConversion $conversion) => $conversion->status === FingerprintConversionStatus::Draft);
            if ($current === null) {
                continue;
            }
            $summary = $this->matcher->match($current)->summary;
            $kpi['mobile_only'] += $summary['without_fingerprint']['with_mobile'];
            $kpi['unknown_ids'] += $summary['unknown_count'];
            $kpi['name_mismatches'] += $summary['name_mismatch_count'];
        }

        return ApiResponse::success([
            'kpi' => $kpi,
            'items' => $all->forPage($page, self::PER_PAGE)
                ->map(fn (FingerprintConversion $conversion) => FingerprintConversionResource::make($conversion)
                    ->withActionCount($actionCounts->get($conversion->id, 0))
                    ->resolve($request))
                ->values(),
            'meta' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $all->count()],
        ], 'Riwayat konversi finger print.');
    }

    /**
     * Unggah file mesin
     *
     * File dibaca sekali dan disimpan sebagai draf. 422 dengan `code`: file_not_recognized, period_mismatch
     * (+ `file_period`), period_locked, invalid_replace.
     */
    public function store(FingerprintConversionStoreRequest $request): JsonResponse
    {
        $conversion = $this->conversions->create(
            $request->file('file'),
            $request->period(),
            $request->group(),
            $request->validated('sub_unit_id'),
            $request->validated('replace_conversion_id'),
        );

        return ApiResponse::success($this->detail($conversion, $request), 'File finger print berhasil dibaca.', 201);
    }

    /**
     * Detail konversi
     */
    public function show(Request $request, FingerprintConversion $conversion): JsonResponse
    {
        $this->conversions->ensureAccessible($conversion);

        return ApiResponse::success($this->detail($conversion, $request), 'Detail konversi finger print.');
    }

    /**
     * Hasil pencocokan ID mesin
     *
     * Semua ID mesin tanpa paging. `result`: auto_registration | saved_mapping | name_mismatch | unknown | ignored |
     * skipped_no_scan | skipped_not_in_category | skipped_out_of_scope.
     */
    public function matches(FingerprintConversion $conversion): JsonResponse
    {
        $this->conversions->ensureAccessible($conversion);
        $result = $this->matcher->match($conversion);

        return ApiResponse::success(['summary' => $result->summary, 'rows' => $result->rows], 'Hasil pencocokan ID mesin.');
    }

    /**
     * Saran karyawan untuk satu ID mesin
     *
     * Karyawan kategori konversi yang aktif di periode & dalam cakupan akun, urut kemiripan nama (0–100).
     */
    public function suggestions(FingerprintSuggestionRequest $request, FingerprintConversion $conversion): JsonResponse
    {
        $this->conversions->ensureAccessible($conversion);
        $scanRow = $conversion->scans()->where('machine_id', $request->validated('machine_id'))->first();
        abort_if($scanRow === null, 404, 'ID mesin tidak ada di file konversi ini.');

        $period = new AttendancePeriod($conversion->period);
        $inScope = $this->matcher->inScope($conversion, $period);
        $candidates = MachineIdMappingService::rankCandidates(
            $inScope->map(fn (PeriodEmployee $item) => $item->employee)->values(),
            $scanRow->machine_name,
            $request->validated('search'),
            fn ($employee) => $this->matcher->employeeSummary($employee, $inScope->get($employee->id)),
        );

        return ApiResponse::success($candidates, 'Saran karyawan.');
    }

    /**
     * Pratinjau Daftar Hadir
     *
     * Per karyawan tercocokkan × SELURUH tanggal periode. `cells[].flag`: from_mobile | conflict | carried_over |
     * night_scan_no_schedule | outside_file (tanggal di luar rentang file: tidak ditulis, tidak ikut total) | null; `source`: finger_print | import_excel | mobile | supervisor | manual | null (kosong).
     */
    public function preview(FingerprintPreviewRequest $request, FingerprintConversion $conversion): JsonResponse
    {
        $this->conversions->ensureAccessible($conversion);
        $result = $this->preview->build($conversion);
        $page = (int) $request->validated('page', 1);
        $perPage = (int) $request->validated('per_page', self::PER_PAGE);
        $rows = FingerprintPreview::page($result, $request->validated(), $page, $perPage);

        return ApiResponse::success([
            'summary' => $result->summary,
            'dates' => $result->dates,
            'rows' => $rows['rows'],
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $rows['total']],
        ], 'Pratinjau konversi finger print.');
    }

    /**
     * Terapkan ke Daftar Hadir
     *
     * Menulis hasil pratinjau (sumber finger_print). Hari mobile / atasan / manual yang ada scan diganti K (conflict_count),
     * isi lamanya jadi referensi. Konversi lain yang masih
     * diterapkan untuk periode + kategori + sub unit yang sama menjadi superseded. 422 period_locked bila periode dikunci.
     */
    public function apply(FingerprintConversion $conversion, FingerprintApplyService $applyService): JsonResponse
    {
        $this->conversions->ensureAccessible($conversion);

        return ApiResponse::success($applyService->apply($conversion), 'Konversi finger print berhasil diterapkan.');
    }

    /**
     * Batalkan penerapan
     *
     * Hari yang masih berasal dari konversi ini dipulihkan; yang sudah diubah sumber lain dilewati (skipped_days).
     * Konversi kembali draft; konversi yang tadinya digantikan kembali applied (reactivated).
     */
    public function cancelApply(FingerprintConversion $conversion, FingerprintApplyService $applyService): JsonResponse
    {
        $this->conversions->ensureAccessible($conversion);

        return ApiResponse::success($applyService->cancel($conversion), 'Penerapan konversi finger print dibatalkan.');
    }

    /**
     * Unduh Daftar Hadir hasil konversi (Excel)
     *
     * Template Daftar Hadir (sama dengan Unggah Absensi) berisi Daftar Hadir setelah konversi diterapkan, sehingga
     * bisa diunggah ulang. Satu file per kategori: ?employee_category=casual|daily_worker WAJIB untuk konversi kelompok
     * all (kosong = 422). Nama file di header Content-Disposition.
     */
    public function export(FingerprintExportRequest $request, FingerprintConversion $conversion, FingerprintExport $export): BinaryFileResponse
    {
        $this->conversions->ensureAccessible($conversion);
        $file = $export->write($conversion, $request->category());

        return response()
            ->file($file['path'], [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$file['file_name'].'"; filename*=UTF-8\'\''.rawurlencode($file['file_name']),
            ])
            ->deleteFileAfterSend();
    }

    /**
     * Unduh file asli
     */
    public function originalFile(FingerprintConversion $conversion): StreamedResponse
    {
        $this->conversions->ensureAccessible($conversion);
        $disk = Storage::disk(FingerprintConversionService::disk());
        abort_unless($disk->exists($conversion->file_path), 404, 'File asli tidak ditemukan.');

        return $disk->download($conversion->file_path, $conversion->file_name);
    }

    /**
     * Unduh contoh file "Daftar Catatan"
     *
     * File sintetis (ID & nama palsu) dengan tata letak sama seperti ekspor mesin, untuk bulan berjalan.
     */
    public function sampleFile(): StreamedResponse
    {
        $spreadsheet = FingerprintSampleWorkbook::sample(now()->format('Y-m'));

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'Contoh Daftar Catatan Finger Print.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Konversi + raw_preview (20 ID pertama; days = 5 tanggal pertama rentang file) + apply_result. */
    private function detail(FingerprintConversion $conversion, Request $request): array
    {
        $conversion->loadMissing(['subUnit', 'creator', 'applier']);
        $actionCount = $conversion->status === FingerprintConversionStatus::Draft ? $this->matcher->match($conversion)->actionCount() : 0;

        $dates = [];
        for ($date = $conversion->file_period_start->copy(); $date->lessThanOrEqualTo($conversion->file_period_end) && count($dates) < self::RAW_PREVIEW_DATES; $date->addDay()) {
            $dates[] = $date->toDateString();
        }

        return [
            ...FingerprintConversionResource::make($conversion)->withActionCount($actionCount)->resolve($request),
            'raw_preview' => $conversion->scans()->limit(self::RAW_PREVIEW_ROWS)->get()->map(fn ($row) => [
                'machine_id' => $row->machine_id,
                'machine_name' => $row->machine_name,
                'days' => array_map(fn (string $date) => $row->scans[$date] ?? [], $dates),
            ])->all(),
            'apply_result' => $conversion->apply_result,
        ];
    }

    /**
     * Karyawan terisi & hari K bersumber finger_print di periode itu, karyawan kelompok itu dalam cakupan akun.
     *
     * @return array{employees_filled: int, k_days: int}
     */
    private function fingerprintDays(AttendancePeriod $period, FingerprintEmployeeGroup $group): array
    {
        $query = AttendanceDay::query()
            ->join('employees as e', 'e.id', '=', 'attendance_days.employee_id')
            ->where('attendance_days.source', AttendanceSource::FingerPrint)
            ->where('attendance_days.status_code', AttendanceCode::Work)
            ->where('attendance_days.date', '>=', $period->start()->toDateString())
            ->where('attendance_days.date', '<', $period->end()->addDay()->toDateString())
            ->whereIn('e.employment_status', $group->employmentStatusValues());
        $this->access->scopeEmployeeColumn($query, 'attendance_days.employee_id');

        return [
            'employees_filled' => (clone $query)->distinct()->count('attendance_days.employee_id'),
            'k_days' => $query->count(),
        ];
    }
}
