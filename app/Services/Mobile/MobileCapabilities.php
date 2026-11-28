<?php

namespace App\Services\Mobile;

use App\Enums\EmployeeActiveStatus;
use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Models\SelfServiceSetting;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * KEMAMPUAN AKUN DI APLIKASI MOBILE, dihitung dari data setiap kali diminta (PRD 3, 9.1), tidak disimpan:
 *
 *   clock_self          karyawan aktif berstatus Karyawan Casual
 *   clock_subordinates  punya bawahan aktif berstatus Casual lewat relasi jabatan (seluruh keturunan, semua status atasan)
 *   approve             punya bawahan aktif lewat relasi jabatan (tahap 2: persetujuan pengajuan)
 *   self_service        status kepegawaian termasuk Aturan Pengajuan (bawaan: Karyawan Casual)
 *   submit_overtime     jabatan utama Mandor (judul memuat "Mandor") atau BRM-5 ke atas (brm_level ≤ 5), semua status
 *                       kepegawaian (keputusan pemilik 28 Nov 2026). Hanya mereka yang bisa mengajukan lembur, untuk diri
 *                       sendiri dan bawahannya.
 */
class MobileCapabilities
{
    /** BRM terendah yang masih boleh mengajukan lembur (1 Manager … 6 Pelaksana). */
    public const OVERTIME_MAX_BRM_LEVEL = 5;

    private ?SelfServiceSetting $settings = null;

    public function __construct(private SupervisorTree $tree) {}

    /**
     * @return array{clock_self: bool, clock_subordinates: bool, subordinate_count: int, approve: bool, self_service: bool, submit_overtime: bool}
     */
    public function of(Employee $employee, ?Carbon $date = null): array
    {
        $date ??= LocalTime::today();
        $active = $employee->active_status === EmployeeActiveStatus::Active->value;
        $subordinates = $active ? $this->activeSubordinates($employee, $date) : [];
        $casualCount = count(array_filter($subordinates, fn (string $status) => $status === EmploymentStatus::Casual->value));

        return [
            'clock_self' => $active && $employee->employment_status === EmploymentStatus::Casual->value,
            'clock_subordinates' => $casualCount > 0,
            'subordinate_count' => $casualCount,
            'approve' => $subordinates !== [],
            'self_service' => $active && ($this->settings ??= SelfServiceSetting::current())->allowsEmploymentStatus($employee->employment_status),
            'submit_overtime' => $active && self::canSubmitOvertime($employee, $date),
        ];
    }

    /** Jabatan utama pada tanggal itu Mandor atau BRM-5 ke atas (angka BRM kecil = jabatan tinggi). */
    public static function canSubmitOvertime(Employee $employee, Carbon $date): bool
    {
        $employee->loadMissing('assignments.position');
        $position = $employee->mainAssignment($date)?->position;
        if ($position === null) {
            return false;
        }

        return str_contains(mb_strtolower($position->title), 'mandor') || $position->brm_level <= self::OVERTIME_MAX_BRM_LEVEL;
    }

    /** Bentuk yang dikirim ke aplikasi (GET /mobile/me). */
    public function forApp(Employee $employee): array
    {
        $capabilities = $this->of($employee);

        return [
            'can_clock_self' => $capabilities['clock_self'],
            'can_clock_for_subordinates' => $capabilities['clock_subordinates'],
            'can_approve' => $capabilities['approve'],
            'can_self_service' => $capabilities['self_service'],
            'can_submit_overtime' => $capabilities['submit_overtime'],
        ];
    }

    /**
     * Bawahan Casual yang aktif pada tanggal itu = yang boleh diabsenkan (PROXY-01).
     *
     * @return list<string> id karyawan
     */
    public function casualSubordinateIds(Employee $supervisor, Carbon|string $date): array
    {
        return array_keys(array_filter(
            $this->activeSubordinates($supervisor, Carbon::parse($date)),
            fn (string $status) => $status === EmploymentStatus::Casual->value,
        ));
    }

    /**
     * Bawahan aktif (semua status) pada tanggal itu: [id karyawan => status kepegawaian].
     *
     * @return array<string, string>
     */
    public function activeSubordinates(Employee $supervisor, Carbon $date): array
    {
        $ids = $this->tree->subordinateIdsOf($supervisor->id, $date);
        if ($ids === []) {
            return [];
        }

        $statuses = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $statuses += Employee::query()
                ->whereKey($chunk)
                ->where('active_status', EmployeeActiveStatus::Active->value)
                ->pluck('employment_status', 'id')
                ->all();
        }

        return $statuses;
    }
}
