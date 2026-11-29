<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Support\SubUnitAccess;
use Closure;

/**
 * BARIS UNGGAHAN KARYAWAN YANG TIDAK DIKELOLA (Admin Sub Unit). Baris karyawan di luar daftar karyawan dikelola akun
 * ditolak PER BARIS: status "salah", kolom "No. Registrasi", pesan "Karyawan tidak termasuk karyawan yang Anda kelola",
 * dan `outside_sub_unit = true`. Baris seperti ini tidak disimpan, tetapi TIDAK menggagalkan unggahan
 * (lihat AttendanceImportService::rejectInvalidRows); baris lain tetap diproses.
 */
class OutsideSubUnit
{
    public const MESSAGE = 'Karyawan tidak termasuk karyawan yang Anda kelola';

    /**
     * Pemeriksa "karyawan ini di luar daftar karyawan dikelola?". Superadmin: selalu false.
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

    /** Tandai baris hasil pemeriksaan sebagai baris karyawan yang tidak dikelola ($column = label kolom kunci identitas). */
    public static function reject(array &$result, string $column = 'No. Registrasi'): void
    {
        $result['errors'][] = ['column' => $column, 'message' => self::MESSAGE];
        $result['outside_sub_unit'] = true;
    }

    /** Baris ini hanya ditolak karena karyawannya tidak dikelola (tidak menggagalkan unggahan)? */
    public static function isOnlyReason(array $row): bool
    {
        return ($row['outside_sub_unit'] ?? false) === true && count($row['errors']) === 1;
    }
}
