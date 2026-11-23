<?php

namespace App\Services\Employee;

use App\Models\Employee;
use App\Models\WorkGroupMember;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * BENTUK `employee` SERAGAM untuk semua tabel web desain v2 (Bagian A):
 *
 *   { id, name, photo_url, nik, registration_number, employment_status, position_title, division_name,
 *     sub_unit: { id, name } | null, placement_object_name, work_group_name }
 *
 * Jabatan, bidang, sub unit, objek penempatan, dan regu diambil PADA TANGGAL DATA (tanggal absen / lembur), bukan hari
 * ini. Nilai yang tidak ada = null. Muat relasi EmployeeIdentity::RELATIONS lebih dulu supaya tidak N+1.
 */
class EmployeeIdentity
{
    /** Relasi yang dibaca of(). */
    public const RELATIONS = [
        'photo', 'assignments.position.division', 'assignments.subUnit', 'assignments.placementObject', 'workGroupMemberships.workGroup',
    ];

    /**
     * Relasi untuk with() dari model yang punya relasi `employee`.
     *
     * @return list<string>
     */
    public static function relationsVia(string $relation = 'employee'): array
    {
        return array_map(fn (string $path) => "{$relation}.{$path}", self::RELATIONS);
    }

    /** @return array<string, mixed> */
    public static function of(Employee $employee, Carbon|string|null $date = null): array
    {
        $day = $date === null ? LocalTime::today() : Carbon::parse($date)->startOfDay();
        $employee->loadMissing(self::RELATIONS);
        $main = $employee->mainAssignment($day);
        $groups = $employee->workGroupMemberships
            ->filter(fn (WorkGroupMember $member) => $member->isActiveOn($day->toDateString()) && $member->workGroup !== null)
            ->map(fn (WorkGroupMember $member) => $member->workGroup->name)
            ->unique()
            ->sort()
            ->values();

        return [
            'id' => $employee->id,
            'name' => $employee->name,
            'photo_url' => $employee->photoUrl(),
            'nik' => $employee->nik,
            'registration_number' => $employee->registration_number,
            'employment_status' => $employee->employment_status,
            'position_title' => $main?->position?->title,
            'division_name' => $main?->position?->division?->name,
            'sub_unit' => $main?->subUnit === null ? null : ['id' => $main->subUnit->id, 'name' => $main->subUnit->name],
            'placement_object_name' => $main?->placementObject?->name,
            'work_group_name' => $groups->isEmpty() ? null : $groups->implode(', '),
        ];
    }
}
