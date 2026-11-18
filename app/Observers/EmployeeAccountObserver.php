<?php

namespace App\Observers;

use App\Models\Employee;

/**
 * Salinan data karyawan di akun login ikut berubah (PRD 8.2 "Sinkron dengan employees"):
 * nama, email, NIK, dan No. Registrasi karyawan → users. Tabrakan pengenal dengan akun lain dicegah lebih dulu oleh
 * validasi form karyawan (EmployeeRequest, LoginIdentifiers).
 */
class EmployeeAccountObserver
{
    private const COPIED_FIELDS = ['name', 'email', 'nik', 'registration_number'];

    public function updated(Employee $employee): void
    {
        $changed = array_intersect(self::COPIED_FIELDS, array_keys($employee->getChanges()));
        if ($changed === []) {
            return;
        }

        $user = $employee->user;
        if ($user === null) {
            return;
        }

        $values = [];
        foreach ($changed as $field) {
            $values[$field] = $employee->getAttribute($field);
        }

        // Email akun web yang diisi manual tidak dikosongkan hanya karena email karyawan dihapus.
        if (array_key_exists('email', $values) && $values['email'] === null && $user->role !== null) {
            unset($values['email']);
        }

        $user->update($values);
    }
}
