<?php

namespace Tests;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Tambahkan karyawan ke daftar karyawan dikelola akun Admin Sub Unit (cakupan datanya). */
    protected function manageEmployees(User $admin, Employee|string ...$employees): User
    {
        $admin->managedEmployees()->syncWithoutDetaching(array_map(
            fn (Employee|string $employee) => is_string($employee) ? $employee : $employee->id,
            $employees,
        ));

        return $admin;
    }
}
