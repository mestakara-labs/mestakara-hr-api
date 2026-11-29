<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\ManagedEmployeesRequest;
use App\Http\Resources\Account\UserAccountResource;
use App\Models\User;
use App\Services\Account\ManagedEmployeeService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Menu Manajemen Role: karyawan yang dikelola akun Admin Sub Unit (hanya ability akun.kelola = Superadmin).
 *
 *   GET /admin-accounts/employee-options          semua karyawan aktif (tanpa halaman)
 *   GET /admin-accounts/{id}/managed-employees    { employee_ids }
 *   PUT /admin-accounts/{id}/managed-employees    { employee_ids } -> akun (UserAccountResource)
 */
class ManagedEmployeeController extends Controller
{
    public function __construct(private ManagedEmployeeService $managedEmployees) {}

    /**
     * Pilihan karyawan
     *
     * Semua karyawan aktif: `{ items: [{ employee, brm_level, has_mobile_account, admin_account_id }] }`. `employee` =
     * bentuk seragam EmployeeIdentity per hari ini. Front end menyaring, mengurutkan, dan menghalamankan sendiri.
     */
    public function options(): JsonResponse
    {
        return ApiResponse::success(['items' => $this->managedEmployees->options()], 'Pilihan karyawan.');
    }

    /**
     * Daftar karyawan dikelola
     *
     * Akun Superadmin = 422 (mengelola semua karyawan).
     */
    public function show(User $user): JsonResponse
    {
        return ApiResponse::success(['employee_ids' => $this->managedEmployees->idsOf($user)], 'Daftar karyawan yang dikelola.');
    }

    /**
     * Simpan daftar karyawan dikelola
     *
     * Mengganti seluruh daftar. Minimal satu karyawan, semuanya karyawan aktif; akun Superadmin = 422.
     */
    public function update(ManagedEmployeesRequest $request, User $user): JsonResponse
    {
        $this->managedEmployees->replace($user, $request->employeeIds());

        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Daftar karyawan yang dikelola berhasil disimpan.');
    }
}
