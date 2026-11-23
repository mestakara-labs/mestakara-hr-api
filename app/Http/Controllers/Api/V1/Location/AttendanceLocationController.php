<?php

namespace App\Http\Controllers\Api\V1\Location;

use App\Enums\AttendanceMode;
use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Location\AttendanceLocationRequest;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\Employee;
use App\Models\WorkGroup;
use App\Services\Audit\AuditLogger;
use App\Services\Mobile\LocationReview;
use App\Support\ApiResponse;
use App\Support\LocalTime;
use App\Support\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Master LOKASI ABSEN (Bagian B).
 *
 *   GET    /attendance-locations?search=&status=active|inactive&sub_unit_id=&page=&per_page=   (regu.kelola: untuk memilih)
 *   GET    /attendance-locations/summary                                                        (lokasi-absen.kelola)
 *   GET    /attendance-locations/{attendance_location}   item + recent_events                    (lokasi-absen.kelola)
 *   POST   /attendance-locations                                                                (lokasi-absen.kelola)
 *   PUT    /attendance-locations/{attendance_location}                                          (lokasi-absen.kelola)
 *   DELETE /attendance-locations/{attendance_location}   hanya bila belum pernah dipakai absen   (lokasi-absen.kelola)
 *
 * Item: { id, name, sub_unit: {id, name} | null, latitude, longitude, radius_m, is_active, notes,
 *         work_groups: [{id, name}], work_groups_count, events_this_month, outside_area_this_month: {count, rate},
 *         needs_review, review_reasons: [], last_used_at, updated_at, updated_by }
 */
class AttendanceLocationController extends Controller
{
    private const RELATIONS = ['subUnit:id,name', 'workGroups:id,name', 'editor:id,name'];

    public function __construct(private LocationReview $review) {}

    /**
     * Daftar lokasi absen
     *
     * per_page=all = semua lokasi (untuk peta).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
            'sub_unit_id' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'regex:/^(all|[1-9]\d{0,2})$/'],
        ]);
        $search = trim((string) $request->input('search'));

        $query = AttendanceLocation::query()
            ->with(self::RELATIONS)
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
            ->when($request->input('status'), fn (Builder $query, string $status) => $query->where('is_active', $status === 'active'))
            ->when($request->input('sub_unit_id'), fn (Builder $query, string $subUnitId) => $query->where('sub_unit_id', $subUnitId))
            ->orderByDesc('is_active')
            ->orderBy('name');

        $page = Paginated::of($query, $request->input('per_page'), $request->input('page'), fn (AttendanceLocation $location) => $location);
        $stats = $this->review->statsFor(array_map(fn (AttendanceLocation $location) => $location->id, $page['items']));
        $page['items'] = array_map(fn (AttendanceLocation $location) => $this->item($location, $stats[$location->id]), $page['items']);

        return ApiResponse::success($page, 'Daftar lokasi absen.');
    }

    /**
     * Detail lokasi absen
     *
     * Item daftar + recent_events: maks. 20 absen mobile terbaru bulan ini yang memakai lokasi ini (pin di peta).
     */
    public function show(AttendanceLocation $attendanceLocation): JsonResponse
    {
        return ApiResponse::success([
            ...$this->item($attendanceLocation->load(self::RELATIONS)),
            'recent_events' => $this->review->recentEvents($attendanceLocation),
        ], 'Detail lokasi absen.');
    }

    /**
     * Ringkasan lokasi absen
     */
    public function summary(): JsonResponse
    {
        $month = LocalTime::today()->startOfMonth();
        $events = fn () => AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereDateBetween('work_date', $month->toDateString(), $month->copy()->endOfMonth()->toDateString());
        $selfEvents = $events()->whereNull('recorded_by')->where('attendance_mode', AttendanceMode::Regular->value)->count();
        $outside = $events()->whereNull('recorded_by')->where('attendance_mode', AttendanceMode::Regular->value)->where('is_valid', false)->count();

        return ApiResponse::success([
            'active' => AttendanceLocation::query()->where('is_active', true)->count(),
            'inactive' => AttendanceLocation::query()->where('is_active', false)->count(),
            'work_groups_with_location' => WorkGroup::query()->whereHas('locations')->count(),
            'work_groups_total' => WorkGroup::query()->count(),
            'mobile_events_this_month' => $events()->count(),
            'casual_employees' => Employee::query()
                ->where('employment_status', EmploymentStatus::Casual->value)
                ->where('active_status', EmployeeActiveStatus::Active->value)
                ->count(),
            'outside_area' => ['count' => $outside, 'rate' => $selfEvents === 0 ? 0.0 : round($outside / $selfEvents * 100, 1)],
            ...$this->review->summary(),
        ], 'Ringkasan lokasi absen.');
    }

    /**
     * Tambah lokasi absen
     */
    public function store(AttendanceLocationRequest $request): JsonResponse
    {
        $location = DB::transaction(function () use ($request) {
            $location = AttendanceLocation::query()->create([...$request->locationData(), 'updated_by' => $request->user()->id]);
            $this->syncWorkGroups($location, $request->workGroupIds());

            return $location;
        });

        return ApiResponse::success($this->item($location->load(self::RELATIONS)), 'Lokasi absen berhasil ditambahkan.', 201);
    }

    /**
     * Ubah lokasi absen
     *
     * Nonaktif = tidak dikirim ke HP dan tidak dipakai cek area; absen lama tetap.
     */
    public function update(AttendanceLocationRequest $request, AttendanceLocation $attendanceLocation): JsonResponse
    {
        DB::transaction(function () use ($request, $attendanceLocation) {
            $attendanceLocation->fill($request->locationData());
            $groupsChanged = $this->syncWorkGroups($attendanceLocation, $request->workGroupIds());
            // Perubahan regu ikut dihitung: kolom "Diperbarui" di web ikut maju.
            if ($attendanceLocation->isDirty() || $groupsChanged) {
                $attendanceLocation->updated_by = $request->user()->id;
                $attendanceLocation->updated_at = now();
                $attendanceLocation->save();
            }
        });

        return ApiResponse::success($this->item($attendanceLocation->refresh()->load(self::RELATIONS)), 'Lokasi absen berhasil diperbarui.');
    }

    /**
     * Hapus lokasi absen
     *
     * 422 bila lokasi sudah pernah dipakai absen (nonaktifkan saja).
     */
    public function destroy(AttendanceLocation $attendanceLocation): JsonResponse
    {
        if ($attendanceLocation->events()->exists()) {
            throw ValidationException::withMessages(['location' => 'Lokasi sudah pernah dipakai absen. Nonaktifkan lokasi ini, jangan dihapus.']);
        }

        DB::transaction(function () use ($attendanceLocation) {
            $attendanceLocation->workGroups()->detach();
            $attendanceLocation->delete();
        });

        return ApiResponse::success(null, 'Lokasi absen berhasil dihapus.');
    }

    /**
     * @param  list<string>|null  $workGroupIds
     * @return bool regu berubah?
     */
    private function syncWorkGroups(AttendanceLocation $location, ?array $workGroupIds): bool
    {
        if ($workGroupIds === null) {
            return false;
        }

        $before = $location->workGroups()->orderBy('name')->pluck('name')->implode(', ');
        $changes = $location->workGroups()->sync($workGroupIds);
        if ($changes['attached'] === [] && $changes['detached'] === []) {
            return false;
        }

        AuditLogger::record(AuditAction::Updated, AuditEntity::AttendanceLocation, $location->id, $location->name, [
            AuditLogger::change('regu', $before ?: null, $location->workGroups()->orderBy('name')->pluck('name')->implode(', ') ?: null),
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $stats  hasil LocationReview::statsFor() untuk lokasi ini (null = dihitung)
     * @return array<string, mixed>
     */
    private function item(AttendanceLocation $location, ?array $stats = null): array
    {
        $stats ??= $this->review->statsFor([$location->id])[$location->id];
        $reasons = $this->review->reasons($location, $stats, $location->workGroups->count());

        return [
            ...$location->summary(),
            'sub_unit' => $location->subUnit === null ? null : ['id' => $location->subUnit->id, 'name' => $location->subUnit->name],
            'notes' => $location->notes,
            'work_groups' => $location->workGroups->sortBy('name')->map(fn (WorkGroup $group) => ['id' => $group->id, 'name' => $group->name])->values(),
            'work_groups_count' => $location->workGroups->count(),
            'events_this_month' => $stats['events_this_month'],
            'outside_area_this_month' => $stats['outside_area_this_month'],
            'needs_review' => $reasons !== [],
            'review_reasons' => $reasons,
            'last_used_at' => $stats['last_used_at'],
            'updated_at' => LocalTime::isoInstant($location->updated_at),
            'updated_by' => $location->editor?->name,
        ];
    }
}
