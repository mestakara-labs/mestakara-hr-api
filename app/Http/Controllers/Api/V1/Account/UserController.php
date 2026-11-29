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
 *   POST   /admin-accounts                    tambah
 *   GET    /admin-accounts/{id}               detail
 *   PUT    /admin-accounts/{id}               ubah (password diisi = reset kata sandi)
 *   DELETE /admin-accounts/{id}               hapus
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
     * NIK & No. Registrasi akun disalin dari data karyawan. Admin Sub Unit wajib punya sub_unit_id; Admin SDM tidak.
     * Karyawan yang sudah punya akun aplikasi mobile: akun yang sama diberi peran (kata sandi boleh dikosongkan).
     */
    public function store(UserRequest $request): JsonResponse
    {
        $user = $this->accounts->create($request->accountData(), $request->targetAccount());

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
     * Ditolak (422) kalau menurunkan peran Admin SDM aktif terakhir.
     */
    public function update(UserRequest $request, User $user): JsonResponse
    {
        $user = $this->accounts->update($user, $request->accountData());

        return ApiResponse::success(UserAccountResource::make($user->load(UserAccountResource::RELATIONS)), 'Akun berhasil diperbarui.');
    }

    /**
     * Hapus akun
     *
     * Ditolak (422) untuk akun sendiri dan Admin SDM aktif terakhir.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->accounts->delete($user, $request->user());

        return ApiResponse::success(null, 'Akun berhasil dihapus.');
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
