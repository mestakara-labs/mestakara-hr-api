<?php

namespace App\Enums;

/**
 * Peran akun login (users.role).
 *
 * Nilai disimpan sebagai teks yang sama persis dengan yang dipakai front end.
 *   - Admin SDM      : Kantor Induk, semua akses, semua sub unit (users.sub_unit_id kosong).
 *   - Admin Sub Unit : terbatas pada SATU sub unit (users.sub_unit_id wajib diisi).
 */
enum UserRole: string
{
    case AdminSdm = 'Admin SDM';
    case AdminSubUnit = 'Admin Sub Unit';

    /**
     * Matriks kemampuan: ability yang dimiliki peran ini. SATU-SATUNYA tempat matriks ditulis.
     *
     * @return list<Ability>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::AdminSdm => Ability::cases(),
            self::AdminSubUnit => [
                Ability::DashboardView,
                Ability::AnalyticsView,
                Ability::EmployeeView,
                Ability::EmployeeEditPersonal,
                Ability::AttendanceManage,
                Ability::OvertimeManage,
                Ability::ScheduleManage,
                Ability::WorkGroupManage,
                Ability::MasterView,
                Ability::MobileAccountView,
                Ability::MobileAccountAssist,
                Ability::FlaggedAttendanceReview,
                Ability::OvertimeRecap,
                Ability::ManualAttendanceManage,
                Ability::AttendanceRecapView,
            ],
        };
    }

    /** Peran ini terbatas pada satu sub unit (wajib punya users.sub_unit_id)? */
    public function needsSubUnit(): bool
    {
        return $this === self::AdminSubUnit;
    }
}
