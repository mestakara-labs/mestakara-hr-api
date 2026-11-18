<?php

namespace App\Http\Requests\Mobile;

use Illuminate\Foundation\Http\FormRequest;

/** POST /mobile/login { login, password, device_id, device_name?, platform?, os_version?, app_version? } */
class MobileLoginRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Email, NIK, No. Registrasi, atau username. */
            'login' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:100'],
            /** UUID perangkat dari aplikasi. */
            'device_id' => ['required', 'string', 'max:100'],
            /** @example Xiaomi Redmi 13C */
            'device_name' => ['nullable', 'string', 'max:150'],
            /** @example android */
            'platform' => ['nullable', 'string', 'max:30'],
            'os_version' => ['nullable', 'string', 'max:50'],
            'app_version' => ['nullable', 'string', 'max:30'],
        ];
    }

    public function messages(): array
    {
        return [
            'login.required' => 'Pengenal akun wajib diisi.',
            'password.required' => 'Kata sandi wajib diisi.',
            'device_id.required' => 'device_id wajib dikirim.',
        ];
    }
}
