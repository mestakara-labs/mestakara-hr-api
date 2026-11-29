<?php

namespace App\Http\Requests\Account;

use App\Enums\EmployeeActiveStatus;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Isian form akun role (menu Manajemen Role).
 *
 *   Tambah: { employee_id, role, sub_unit_id, managed_employee_ids }
 *   Ubah:   { role, sub_unit_id }   (karyawan tidak bisa diganti)
 *
 * Akun role TIDAK punya kredensial sendiri: peran diberikan ke akun mobile karyawan (baris users yang sama), jadi
 * nama, email, NIK, dan kata sandinya = akun mobile itu. Kata sandi diubah lewat menu Akun & Perangkat.
 * Aktif/nonaktif lewat endpoint terpisah (/admin-accounts/{id}/activate, /admin-accounts/{id}/deactivate).
 */
class UserRequest extends FormRequest
{
    public const NO_MOBILE_ACCOUNT_MESSAGE = 'Karyawan belum punya akun mobile. Buat dulu di menu Akun & Perangkat.';

    public function rules(): array
    {
        $rules = [
            'role' => ['required', Rule::enum(UserRole::class)],
            /** Wajib untuk "Admin Sub Unit"; diabaikan untuk "Superadmin". */
            'sub_unit_id' => ['nullable', 'string', 'exists:sub_units,id'],
        ];

        if ($this->isCreating()) {
            /** Karyawan pemilik akun mobile yang diberi peran. */
            $rules['employee_id'] = ['required', 'string', 'exists:employees,id'];
            /** Karyawan yang dikelola (wajib minimal satu untuk "Admin Sub Unit"; diabaikan untuk "Superadmin"). */
            $rules['managed_employee_ids'] = ['nullable', 'array'];
            $rules['managed_employee_ids.*'] = ['string'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'Karyawan wajib dipilih',
            'employee_id.exists' => 'Karyawan tidak ditemukan',
            'role.required' => 'Peran wajib dipilih',
            'role.enum' => 'Peran tidak dikenal',
            'sub_unit_id.exists' => 'Sub unit tidak ditemukan',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                foreach ($this->findErrors() as $field => $message) {
                    $validator->errors()->add($field, $message);
                }
            },
        ];
    }

    /**
     * Peran & sub unit yang siap disimpan; sub unit dikosongkan untuk Superadmin.
     *
     * @return array{role: UserRole, sub_unit_id: ?string}
     */
    public function roleData(): array
    {
        return [
            'role' => $this->role(),
            'sub_unit_id' => $this->role()->needsSubUnit() ? $this->input('sub_unit_id') : null,
        ];
    }

    /**
     * Id karyawan dikelola dari form tambah (kosong untuk Superadmin).
     *
     * @return list<string>
     */
    public function managedEmployeeIds(): array
    {
        return $this->role()->needsSubUnit() ? array_values((array) $this->input('managed_employee_ids', [])) : [];
    }

    /** Akun mobile karyawan yang dipilih (saat menambah); sudah dipastikan ada oleh validasi. */
    public function mobileAccount(): User
    {
        return User::query()->where('employee_id', $this->input('employee_id'))->firstOrFail();
    }

    /**
     * Aturan yang melibatkan beberapa isian: [isian => pesan].
     *
     * @return array<string, string>
     */
    private function findErrors(): array
    {
        $errors = [];

        if ($this->role()->needsSubUnit() && ! filled($this->input('sub_unit_id'))) {
            $errors['sub_unit_id'] = 'Sub unit wajib dipilih untuk Admin Sub Unit';
        }

        if (! $this->isCreating()) {
            return $errors;
        }

        $employee = Employee::findOrFail($this->input('employee_id'));
        $account = User::query()->where('employee_id', $employee->id)->first();
        if ($employee->active_status === EmployeeActiveStatus::Inactive->value) {
            $errors['employee_id'] = 'Karyawan sudah nonaktif';
        } elseif ($account === null) {
            $errors['employee_id'] = self::NO_MOBILE_ACCOUNT_MESSAGE;
        } elseif ($account->role !== null) {
            $errors['employee_id'] = 'Karyawan ini sudah punya akun role';
        } elseif (! $account->is_active) {
            $errors['employee_id'] = 'Akun mobile karyawan ini nonaktif. Aktifkan dulu di menu Akun & Perangkat.';
        }

        return $errors;
    }

    private function role(): UserRole
    {
        return UserRole::from($this->input('role'));
    }

    /** Menambah akun (bukan mengubah)? */
    private function isCreating(): bool
    {
        return $this->route('user') === null;
    }
}
