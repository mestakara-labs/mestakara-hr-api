<?php

namespace App\Services\Mobile;

use App\Models\AttendanceLocation;
use App\Models\WorkGroupMember;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * PENGECEKAN AREA absen sendiri (PRD 5): absen valid bila (jarak ke lokasi − akurasi GPS) ≤ radius untuk SALAH SATU
 * lokasi AKTIF dari regu tempat karyawan menjadi anggota pada tanggal itu. Contoh: radius 100, jarak 120, akurasi 30
 * → jarak efektif 90 → valid.
 */
class AreaCheck
{
    private const EARTH_RADIUS_M = 6371000;

    /**
     * Lokasi aktif semua regu karyawan pada tanggal itu.
     *
     * @return Collection<int, AttendanceLocation>
     */
    public function locationsOf(string $employeeId, Carbon|string $date): Collection
    {
        $day = Carbon::parse($date)->toDateString();

        return AttendanceLocation::query()
            ->active()
            ->whereHas('workGroups', fn ($groups) => $groups->whereIn('work_groups.id', WorkGroupMember::query()
                ->where('employee_id', $employeeId)
                ->whereDate('start_date', '<=', $day)
                ->where(fn ($end) => $end->whereNull('end_date')->orWhereDate('end_date', '>=', $day))
                ->select('work_group_id')))
            ->orderBy('name')
            ->get();
    }

    /**
     * Lokasi terbaik untuk titik itu: yang di dalam area (bila ada), selain itu yang terdekat.
     *
     * @param  Collection<int, AttendanceLocation>  $locations
     * @return array{location: ?AttendanceLocation, distance_m: ?int, effective_distance_m: ?int, inside: bool}
     */
    public function check(Collection $locations, float $latitude, float $longitude, float $accuracy): array
    {
        $best = null;
        foreach ($locations as $location) {
            $distance = self::distance($latitude, $longitude, $location->latitude, $location->longitude);
            $effective = $distance - max($accuracy, 0);
            $margin = $effective - $location->radius_m;
            if ($best === null || $margin < $best['margin']) {
                $best = ['location' => $location, 'distance' => $distance, 'effective' => $effective, 'margin' => $margin];
            }
        }

        if ($best === null) {
            return ['location' => null, 'distance_m' => null, 'effective_distance_m' => null, 'inside' => false];
        }

        return [
            'location' => $best['location'],
            'distance_m' => (int) round($best['distance']),
            'effective_distance_m' => (int) round($best['effective']),
            'inside' => $best['margin'] <= 0,
        ];
    }

    /** Jarak dua titik (meter), rumus haversine. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1, sqrt($a)));
    }
}
