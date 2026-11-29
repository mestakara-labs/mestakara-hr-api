<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UserRequest;
use App\Http\Resources\Account\UserAccountResource;
use App\Models\User;
use App\Services\Account\UserAccountService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Menu Akun: akun login dashboard (hanya ability akun.kelola = Admin SDM).
 *
 *   GET    /admin-accounts                    daftar (urut nama)
 *   POST   /admin-accounts                    tambah = beri peran ke akun mobile karyawan
 *   GET    /admin-accounts/{id}               detail
 *   PUT    /admin-accounts/{id}               ubah peran / sub unit
 *   DELETE /admin-accounts/{id}               hapus = cabut peran (akun mobile tetap)
 *   POST   /admin-accounts/{id}/activate      aktifkan
 *   POST   /admin-accounts/{id}/deactivate    nonaktifkan (token dicabut)
 */
class UserController extends Controller
{
    public function __construct(private UserAccountService $accounts) {}

    /**
     * Daftar akun
     */
    public function index(): JsonResponse
    {
        // Hanya akun berperan web; akun tanpa peran (hanya aplikasi mobile) dikelola di menu Akun & Perangkat.
        return ApiResponse::success(UserAccountResource::collection(User::with(UserAccountResource::RELATIONS)->withWebAccess()->orderBy('name')->get()), 'Daftar akun.');
    }

    /**
     * Tambah akun
     *
     * Peran diberikan ke akun mobile karyawan: login web memakai pengenal & kata sandi akun mobile itu. Karyawan tanpa
     * akun mobile = 422. Admin Sub Unit wajib punya sub_unit_id & managed_employee_ids (minimal satu karyawan aktif).
     */
    public function store(UserRequest $request): JsonResponse
    {
        $user = $this->accounts->create($request->mobileAccount(), $request->roleData(), $request->managedEmployeeIds());

        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Akun berhasil ditambahkan.', 201);
    }

    /**
     * Detail akun
     */
    public function show(User $user): JsonResponse
    {
        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Detail akun.');
    }

    /**
     * Ubah akun
     *
     * Ganti sub unit tidak mengubah daftar karyawan dikelola. Ditolak (422) kalau menurunkan peran Superadmin aktif terakhir.
     */
    public function update(UserRequest $request, User $user): JsonResponse
    {
        $user = $this->accounts->update($user, $request->roleData());

        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Akun berhasil diperbarui.');
    }

    /**
     * Hapus akun
     *
     * Mencabut peran (akun mobile karyawan tetap berjalan). Ditolak (422) untuk akun sendiri dan Superadmin aktif terakhir.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->accounts->delete($user, $request->user());

        return ApiResponse::success(null, 'Peran akun berhasil dicabut.');
    }

    /**
     * Aktifkan akun
     *
     * Ditolak (422) kalau karyawan pemilik akun sudah nonaktif.
     */
    public function activate(User $user): JsonResponse
    {
        $user = $this->accounts->activate($user);

        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Akun berhasil diaktifkan.');
    }

    /**
     * Nonaktifkan akun
     *
     * Akun langsung keluar di semua perangkat. Ditolak (422) untuk akun sendiri dan Admin SDM aktif terakhir.
     */
    public function deactivate(Request $request, User $user): JsonResponse
    {
        $user = $this->accounts->deactivate($user, $request->user());

        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Akun berhasil dinonaktifkan.');
    }
}
