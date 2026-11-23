<?php

namespace App\Services\Mobile;

use App\Enums\AttendanceMode;
use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\WorkGroup;
use App\Models\WorkGroupMember;
use App\Support\LocalTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * STATISTIK & TINJAUAN LOKASI ABSEN (desain v2 Bagian G).
 *
 * Statistik dihitung dari absen mobile DITERIMA bulan berjalan yang memakai lokasi itu. Lokasi AKTIF "perlu ditinjau" bila:
 *   outside_over_threshold  absen di luar area bulan ini > config('hr.location_review.outside_rate') persen
 *   unused_30_days          absen terakhir lebih lama dari config('hr.location_review.unused_days') hari (atau belum pernah)
 *   without_group           belum dipasang ke regu mana pun
 *   low_accuracy            rata-rata akurasi GPS bulan ini > config('hr.location_review.accuracy_m') meter
 */
class LocationReview
{
    public const REASONS = ['outside_over_threshold', 'unused_30_days', 'without_group', 'low_accuracy'];

    /**
     * Statistik per lokasi.
     *
     * @param  list<string>  $locationIds
     * @return array<string, array{events_this_month: int, outside_area_this_month: array{count: int, rate: float}, avg_accuracy_m: ?float, last_used_at: ?string}>
     */
    public function statsFor(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        [$from, $to] = $this->monthRange();
        $monthly = AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereIn('attendance_location_id', $locationIds)
            ->whereDateBetween('work_date', $from, $to)
            ->groupBy('attendance_location_id')
            ->selectRaw('attendance_location_id, COUNT(*) as events, SUM(CASE WHEN is_valid = 0 THEN 1 ELSE 0 END) as outside, AVG(accuracy_m) as accuracy')
            ->get()
            ->keyBy('attendance_location_id');
        $lastUsed = AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereIn('attendance_location_id', $locationIds)
            ->groupBy('attendance_location_id')
            ->selectRaw('attendance_location_id, MAX(occurred_at) as last_used')
            ->pluck('last_used', 'attendance_location_id');

        $stats = [];
        foreach ($locationIds as $id) {
            $row = $monthly->get($id);
            $events = (int) ($row->events ?? 0);
            $outside = (int) ($row->outside ?? 0);
            $stats[$id] = [
                'events_this_month' => $events,
                'outside_area_this_month' => ['count' => $outside, 'rate' => $events === 0 ? 0.0 : round($outside / $events * 100, 1)],
                'avg_accuracy_m' => $row?->accuracy === null ? null : (float) $row->accuracy,
                'last_used_at' => isset($lastUsed[$id]) ? LocalTime::iso(Carbon::parse($lastUsed[$id])) : null,
            ];
        }

        return $stats;
    }

    /**
     * Alasan lokasi perlu ditinjau (kosong = tidak perlu / lokasi nonaktif).
     *
     * @param  array{events_this_month: int, outside_area_this_month: array{count: int, rate: float}, avg_accuracy_m: ?float, last_used_at: ?string}  $stats
     * @return list<string>
     */
    public function reasons(AttendanceLocation $location, array $stats, int $workGroupsCount): array
    {
        if (! $location->is_active) {
            return [];
        }

        $thresholds = self::thresholds();
        $reasons = [];
        if ($stats['outside_area_this_month']['rate'] > $thresholds['outside_rate']) {
            $reasons[] = 'outside_over_threshold';
        }
        $unusedSince = LocalTime::now()->subDays($thresholds['unused_days']);
        if ($stats['last_used_at'] === null || Carbon::parse($stats['last_used_at'])->lt($unusedSince)) {
            // Lokasi baru belum bisa dinilai "tidak dipakai" sebelum umurnya lewat ambang.
            if ($location->created_at === null || $location->created_at->lt($unusedSince)) {
                $reasons[] = 'unused_30_days';
            }
        }
        if ($workGroupsCount === 0) {
            $reasons[] = 'without_group';
        }
        if ($stats['avg_accuracy_m'] !== null && $stats['avg_accuracy_m'] > $thresholds['accuracy_m']) {
            $reasons[] = 'low_accuracy';
        }

        return $reasons;
    }

    /** @return array{outside_rate: float, unused_days: int, accuracy_m: int} */
    public static function thresholds(): array
    {
        return [
            'outside_rate' => (float) config('hr.location_review.outside_rate', 2),
            'unused_days' => (int) config('hr.location_review.unused_days', 30),
            'accuracy_m' => (int) config('hr.location_review.accuracy_m', 50),
        ];
    }

    /**
     * Tambahan ringkasan Lokasi Absen (field lama ada di controller).
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $active = AttendanceLocation::query()->active()->with('subUnit:id,name')->withCount('workGroups')->get();
        $stats = $this->statsFor($active->pluck('id')->all());
        $needsReview = array_fill_keys(self::REASONS, 0);
        $reviewTotal = 0;
        foreach ($active as $location) {
            $reasons = $this->reasons($location, $stats[$location->id], $location->work_groups_count);
            $reviewTotal += $reasons === [] ? 0 : 1;
            foreach ($reasons as $reason) {
                $needsReview[$reason]++;
            }
        }

        return [
            'by_sub_unit' => $active->whereNotNull('sub_unit_id')
                ->groupBy('sub_unit_id')
                ->map(fn (Collection $locations) => [
                    'id' => $locations->first()->sub_unit_id,
                    'name' => $locations->first()->subUnit?->name,
                    'active' => $locations->count(),
                ])
                ->sortBy([['active', 'desc'], ['name', 'asc']])
                ->values()
                ->all(),
            'work_groups' => $this->workGroupCoverage(),
            'area' => $this->area(),
            'needs_review' => ['total' => $reviewTotal, ...$needsReview],
            'review_thresholds' => self::thresholds(),
        ];
    }

    /** @return array{without_location: int, employees_covered: int, employees_uncovered: int, avg_locations_per_group: float} */
    private function workGroupCoverage(): array
    {
        $today = LocalTime::today()->toDateString();
        $groups = WorkGroup::query()->withCount(['locations' => fn (Builder $query) => $query->where('is_active', true)])->get(['id']);
        $coveredGroupIds = $groups->where('locations_count', '>', 0)->pluck('id')->all();
        $members = WorkGroupMember::query()
            ->whereDate('start_date', '<=', $today)
            ->where(fn (Builder $end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->get(['employee_id', 'work_group_id']);
        $covered = $members->whereIn('work_group_id', $coveredGroupIds)->pluck('employee_id')->unique();
        $all = $members->pluck('employee_id')->unique();

        return [
            'without_location' => $groups->where('locations_count', 0)->count(),
            'employees_covered' => $covered->count(),
            'employees_uncovered' => $all->diff($covered)->count(),
            'avg_locations_per_group' => $groups->isEmpty() ? 0.0 : round($groups->avg('locations_count'), 1),
        ];
    }

    /** @return array{inside: int, outside: int, inside_rate: float, avg_accuracy_m: ?int, avg_distance_m: ?int} */
    private function area(): array
    {
        [$from, $to] = $this->monthRange();
        $row = AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->whereNull('recorded_by')
            ->where('attendance_mode', AttendanceMode::Regular->value)
            ->whereNotNull('attendance_location_id')
            ->whereDateBetween('work_date', $from, $to)
            ->selectRaw('SUM(CASE WHEN is_valid = 1 THEN 1 ELSE 0 END) as inside, SUM(CASE WHEN is_valid = 0 THEN 1 ELSE 0 END) as outside, AVG(accuracy_m) as accuracy, AVG(distance_m) as distance')
            ->first();
        $inside = (int) ($row->inside ?? 0);
        $outside = (int) ($row->outside ?? 0);
        $total = $inside + $outside;

        return [
            'inside' => $inside,
            'outside' => $outside,
            'inside_rate' => $total === 0 ? 0.0 : round($inside / $total * 100, 1),
            'avg_accuracy_m' => $row?->accuracy === null ? null : (int) round((float) $row->accuracy),
            'avg_distance_m' => $row?->distance === null ? null : (int) round((float) $row->distance),
        ];
    }

    /**
     * Maks. 20 absen mobile terbaru bulan ini yang memakai lokasi ini (pin di peta).
     *
     * @return list<array{latitude: float, longitude: float, inside: bool}>
     */
    public function recentEvents(AttendanceLocation $location): array
    {
        [$from, $to] = $this->monthRange();

        return AttendanceEvent::query()
            ->where('status', AttendanceEvent::STATUS_ACCEPTED)
            ->where('attendance_location_id', $location->id)
            ->whereNotNull('latitude')
            ->whereDateBetween('work_date', $from, $to)
            ->orderByDesc('occurred_at')
            ->limit(20)
            ->get(['latitude', 'longitude', 'is_valid'])
            ->map(fn (AttendanceEvent $event) => ['latitude' => $event->latitude, 'longitude' => $event->longitude, 'inside' => (bool) $event->is_valid])
            ->all();
    }

    /** @return array{0: string, 1: string} */
    private function monthRange(): array
    {
        $month = LocalTime::today()->startOfMonth();

        return [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
    }
}
