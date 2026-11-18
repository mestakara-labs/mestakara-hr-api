<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\OvertimeSource;
use App\Enums\OvertimeType;
use App\Enums\SelfServiceStatus;
use App\Enums\SelfServiceType;
use App\Http\Controllers\Api\V1\Mobile\Concerns\RequiresSelfService;
use App\Http\Controllers\Controller;
use App\Models\OvertimeEntry;
use App\Models\OvertimeSetting;
use App\Models\SelfServiceRequest;
use App\Models\SelfServiceSetting;
use App\Services\Attendance\DwPay;
use App\Services\SelfService\SelfServicePresenter;
use App\Services\SelfService\SelfServiceService;
use App\Support\LocalTime;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Lembur di aplikasi (tahap 2, mock_overtime.dart).
 *
 *   GET  /mobile/overtimes?month=YYYY-MM   { month, summary, rules_note, items }
 *     items = lembur tercatat (overtime_entries: status approved, source mobile|admin|system)
 *             + pengajuan lembur yang belum disetujui / ditolak (status pending|rejected)
 *   POST /mobile/overtimes                 { date, start_time, end_time, description } → pengajuan ke atasan
 */
class MobileOvertimeController extends Controller
{
    use RequiresSelfService;

    /**
     * Rekap & catatan lembur per bulan
     */
    public function index(Request $request): JsonResponse
    {
        $this->ensureSelfService($request->user());
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $employee = $request->user()->employee;
        $month = Carbon::parse(($request->input('month') ?? LocalTime::today()->format('Y-m')).'-01');
        [$from, $to] = [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
        $setting = OvertimeSetting::current();

        $entries = OvertimeEntry::query()->where('employee_id', $employee->id)->whereDateBetween('date', $from, $to)->get();
        $requests = SelfServiceRequest::query()
            ->where('employee_id', $employee->id)
            ->where('type', SelfServiceType::Overtime)
            ->whereIn('status', [SelfServiceStatus::PendingSupervisor->value, SelfServiceStatus::PendingHr->value, SelfServiceStatus::Rejected->value])
            ->whereDateBetween('start_date', $from, $to)
            ->get();

        $items = collect([
            ...$entries->map(fn (OvertimeEntry $entry) => [
                'id' => $entry->id,
                'date' => $entry->date->toDateString(),
                'start_time' => substr((string) $entry->start_time, 0, 5),
                'end_time' => substr((string) $entry->end_time, 0, 5),
                'hours' => round($entry->duration_minutes / 60, 2),
                'description' => $entry->description,
                'type' => $entry->overtime_type === OvertimeType::DailyWorker ? 'Lembur DW' : 'Reguler',
                'source' => match ($entry->source) {
                    OvertimeSource::Mobile => 'mobile',
                    OvertimeSource::SystemRecommendation => 'system',
                    default => 'admin',
                },
                'status' => 'approved',
            ]),
            ...$requests->map(fn (SelfServiceRequest $item) => [
                'id' => $item->id,
                'date' => $item->start_date->toDateString(),
                'start_time' => SelfServicePresenter::time($item->start_time),
                'end_time' => SelfServicePresenter::time($item->end_time),
                'hours' => $item->duration_hours,
                'description' => $item->reason,
                'type' => 'Reguler',
                'source' => 'mobile',
                'status' => $item->status === SelfServiceStatus::Rejected ? 'rejected' : 'pending',
                'reject_reason' => $item->reject_reason ?? $item->supervisor_reason,
            ]),
        ])->sortByDesc('date')->values();

        $scheme = $employee->load('wageSchemes')->wageSchemeOn($month->copy()->endOfMonth());
        $settings = SelfServiceSetting::current();

        return MobileResponse::ok([
            'month' => $month->format('Y-m'),
            'summary' => [
                'total_hours' => round($items->sum('hours'), 2),
                'count' => $items->count(),
                'approved_hours' => round($entries->sum('duration_minutes') / 60, 2),
                'week_hours' => round($entries->filter(fn (OvertimeEntry $entry) => $entry->date->isSameWeek(LocalTime::today()))->sum('duration_minutes') / 60, 2),
                'max_hours_per_day' => $setting->max_hours_per_day,
                'max_hours_per_week' => $setting->max_hours_per_week,
                'estimated_pay' => $scheme === null ? null : DwPay::make()->payForEntries($scheme, $entries->map(fn (OvertimeEntry $entry) => [
                    'date' => $entry->date->toDateString(), 'duration_minutes' => $entry->duration_minutes,
                ])->all()),
            ],
            'rules_note' => collect([
                "Kelipatan {$setting->time_step_minutes} menit",
                'keterangan wajib diisi',
                "maks. {$setting->max_hours_per_day} jam/hari",
                "dicatat paling lambat H+{$settings->overtime_record_max_days_after}",
                $settings->overtime_min_start_after_shift_minutes === null ? null : "mulai paling cepat {$settings->overtime_min_start_after_shift_minutes} menit setelah shift",
            ])->filter()->implode(' · '),
            'items' => $items,
        ]);
    }

    /**
     * Catat lembur
     *
     * Dikirim ke atasan untuk disetujui. Kode tolak: too_late, overlap, validation_failed, not_allowed.
     */
    public function store(Request $request, SelfServiceService $service, SelfServicePresenter $presenter): JsonResponse
    {
        $this->ensureSelfService($request->user());
        $input = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'description' => ['required', 'string', 'max:1000'],
        ], ['description.required' => 'Keterangan lembur wajib diisi.']);

        $created = $service->submitOvertime($request->user(), $input);

        return MobileResponse::ok([
            'id' => $created->id,
            'date' => $created->start_date->toDateString(),
            'start_time' => SelfServicePresenter::time($created->start_time),
            'end_time' => SelfServicePresenter::time($created->end_time),
            'hours' => $created->duration_hours,
            'description' => $created->reason,
            'type' => 'Reguler',
            'source' => 'mobile',
            'status' => 'pending',
        ], status: 201);
    }
}
