<?php

namespace App\Http\Requests\Account;

use App\Enums\EmployeeActiveStatus;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use App\Support\LoginIdentifiers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Isian form akun login (tambah & ubah): { employee_id, name, email, role, sub_unit_id, password }.
 *
 * NIK akun TIDAK diisi di form: disalin dari data karyawan (lihat accountData()).
 * Aktif/nonaktif lewat endpoint terpisah (/admin-accounts/{id}/activate, /admin-accounts/{id}/deactivate).
 */
class UserRequest extends FormRequest
{
    public function rules(): array
    {
        $currentId = $this->targetAccount()?->id;
        $isNewAccount = $this->currentUser() === null && $this->mobileOnlyAccount() === null;

        return [
            /** Karyawan pemilik akun. Satu karyawan hanya boleh punya satu akun; akun mobile-nya (tanpa peran) diberi peran. */
            'employee_id' => ['required', 'string', 'exists:employees,id', Rule::unique('users', 'employee_id')->ignore($currentId)],
            /** @example Rina Wulandari */
            'name' => ['required', 'string', 'max:150'],
            /** @example rina@agrowisata.test */
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($currentId)],
            'role' => ['required', Rule::enum(UserRole::class)],
            /** Wajib untuk "Admin Sub Unit"; harus kosong untuk "Superadmin". */
            'sub_unit_id' => ['nullable', 'string', 'exists:sub_units,id'],
            /** Wajib saat menambah akun. Saat mengubah: kosong = kata sandi tidak diganti, diisi = reset kata sandi. */
            'password' => [$isNewAccount ? 'required' : 'nullable', 'string', 'min:8', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'Karyawan wajib dipilih',
            'employee_id.exists' => 'Karyawan tidak ditemukan',
            'employee_id.unique' => 'Karyawan ini sudah punya akun',
            'name.required' => 'Nama wajib diisi',
            'email.required' => 'Email wajib diisi',
            'email.email' => 'Format email tidak valid',
            'email.unique' => 'Email "'.$this->input('email').'" sudah dipakai akun lain',
            'role.required' => 'Peran wajib dipilih',
            'role.enum' => 'Peran tidak dikenal',
            'sub_unit_id.exists' => 'Sub unit tidak ditemukan',
            'password.required' => 'Kata sandi wajib diisi',
            'password.min' => 'Kata sandi minimal 8 karakter',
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
     * Data akun yang siap disimpan. NIK disalin dari karyawan; sub unit dikosongkan untuk Admin SDM;
     * kata sandi hanya ikut kalau diisi.
     *
     * @return array<string, mixed>
     */
    public function accountData(): array
    {
        $data = [
            'employee_id' => $this->input('employee_id'),
            'nik' => $this->employee()->nik,
            'registration_number' => $this->employee()->registration_number,
            'name' => $this->input('name'),
            'email' => $this->input('email'),
            'role' => $this->role(),
            'sub_unit_id' => $this->role()->needsSubUnit() ? $this->input('sub_unit_id') : null,
        ];

        if (filled($this->input('password'))) {
            $data['password'] = $this->input('password');
        }

        return $data;
    }

    /**
     * Aturan yang melibatkan beberapa isian: [isian => pesan].
     *
     * @return array<string, string>
     */
    private function findErrors(): array
    {
        $errors = [];
        $hasSubUnit = filled($this->input('sub_unit_id'));

        if ($this->role()->needsSubUnit() && ! $hasSubUnit) {
            $errors['sub_unit_id'] = 'Sub unit wajib dipilih untuk Admin Sub Unit';
        } elseif (! $this->role()->needsSubUnit() && $hasSubUnit) {
            $errors['sub_unit_id'] = 'Superadmin tidak terikat sub unit; kosongkan sub unit';
        }

        $employee = $this->employee();
        if ($employee->active_status === EmployeeActiveStatus::Inactive->value) {
            $errors['employee_id'] = 'Karyawan sudah nonaktif';
        } elseif ($employee->nik !== null && $this->nikUsedByAnotherAccount($employee->nik)) {
            $errors['employee_id'] = "NIK {$employee->nik} sudah dipakai akun lain";
        }

        // Pengenal login unik lintas kolom (email akun lain tidak boleh sama dengan NIK / No. Registrasi / username).
        $conflicts = LoginIdentifiers::conflicts([
            'email' => $this->input('email'),
            'registration_number' => $employee->registration_number,
        ], $this->targetAccount()?->id);
        if (isset($conflicts['email'])) {
            $errors['email'] = $conflicts['email'];
        }
        if (isset($conflicts['registration_number']) && ! isset($errors['employee_id'])) {
            $errors['employee_id'] = $conflicts['registration_number'];
        }

        return $errors;
    }

    /**
     * Akun yang akan disimpan: akun yang sedang diubah, atau saat MENAMBAH akun web untuk karyawan yang sudah punya
     * akun mobile (tanpa peran), akun itu sendiri yang diberi peran (bukan akun baru).
     */
    public function targetAccount(): ?User
    {
        return $this->currentUser() ?? $this->mobileOnlyAccount();
    }

    /** Akun tanpa peran milik karyawan yang dipilih (hanya saat menambah). */
    private function mobileOnlyAccount(): ?User
    {
        if ($this->currentUser() !== null || ! is_string($this->input('employee_id'))) {
            return null;
        }

        return User::query()->where('employee_id', $this->input('employee_id'))->whereNull('role')->first();
    }

    /** NIK karyawan sudah dipakai akun lain (mis. akun awal dari seeder)? */
    private function nikUsedByAnotherAccount(string $nik): bool
    {
        return User::query()
            ->where('nik', $nik)
            ->when($this->targetAccount(), fn ($query, User $current) => $query->whereKeyNot($current->id))
            ->exists();
    }

    private function employee(): Employee
    {
        return Employee::findOrFail($this->input('employee_id'));
    }

    private function role(): UserRole
    {
        return UserRole::from($this->input('role'));
    }

    /** Akun yang sedang diubah (null saat menambah). */
    private function currentUser(): ?User
    {
        return $this->route('user');
    }
}
