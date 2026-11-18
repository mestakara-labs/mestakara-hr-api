<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Support\SubUnitAccess;
use Closure;

/**
 * BARIS UNGGAHAN DARI SUB UNIT LAIN (Admin Sub Unit). Baris karyawan yang tidak bertugas di sub unit akun selama
 * periode itu ditolak PER BARIS: status "salah", kolom "No. Registrasi", pesan "Karyawan bukan dari sub unit Anda",
 * dan `outside_sub_unit = true`. Baris seperti ini tidak disimpan, tetapi TIDAK menggagalkan unggahan
 * (lihat AttendanceImportService::rejectInvalidRows); baris lain tetap diproses.
 */
class OutsideSubUnit
{
    public const MESSAGE = 'Karyawan bukan dari sub unit Anda';

    /**
     * Pemeriksa "karyawan ini di luar sub unit akun selama periode itu?". Admin SDM: selalu false.
     *
     * @return Closure(string): bool
     */
    public static function checker(SubUnitAccess $access, AttendancePeriod $period): Closure
    {
        if (! $access->isLimited()) {
            return fn (string $employeeId) => false;
        }

        $insideIds = $access->scopeEmployeesBetween(Employee::query(), $period->start(), $period->end())->pluck('id')->flip();

        return fn (string $employeeId) => ! $insideIds->has($employeeId);
    }

    /** Tandai baris hasil pemeriksaan sebagai baris sub unit lain. */
    public static function reject(array &$result): void
    {
        $result['errors'][] = ['column' => 'No. Registrasi', 'message' => self::MESSAGE];
        $result['outside_sub_unit'] = true;
    }

    /** Baris ini hanya ditolak karena dari sub unit lain (tidak menggagalkan unggahan)? */
    public static function isOnlyReason(array $row): bool
    {
        return ($row['outside_sub_unit'] ?? false) === true && count($row['errors']) === 1;
    }
}
