<?php

namespace App\Http\Requests\MobileAccount;

use App\Support\LoginIdentifiers;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Isian Akun & Perangkat:
 *   POST /mobile-accounts                      { employee_id, username?, password }
 *   POST /mobile-accounts/bulk                 { employee_ids: [] }
 *   PUT  /mobile-accounts/{user}               { username }
 *   POST /mobile-accounts/{user}/reset-password { password }
 *   POST /mobile-accounts/{user}/unbind-device  { reason, reason_text? }
 */
class MobileAccountRequest extends FormRequest
{
    public const UNBIND_REASONS = [
        'broken' => 'HP rusak',
        'replaced' => 'Ganti HP',
        'lost' => 'HP hilang',
        'other' => 'Lainnya',
    ];

    public function rules(): array
    {
        $action = $this->route()?->getActionMethod();

        return match ($action) {
            'store' => [
                'employee_id' => ['required', 'string', 'exists:employees,id'],
                /** Opsional. Minimal satu huruf, tanpa spasi. */
                'username' => ['nullable', 'string', 'max:50', 'regex:'.LoginIdentifiers::USERNAME_PATTERN],
                'password' => ['required', 'string', 'min:8', 'max:100'],
            ],
            'bulk' => [
                'employee_ids' => ['required', 'array', 'min:1', 'max:500'],
                'employee_ids.*' => ['required', 'string'],
            ],
            'update' => [
                /** null / kosong = hapus username. */
                'username' => ['present', 'nullable', 'string', 'max:50', 'regex:'.LoginIdentifiers::USERNAME_PATTERN],
            ],
            'resetPassword' => [
                'password' => ['required', 'string', 'min:8', 'max:100'],
            ],
            'unbindDevice' => [
                /** broken (HP rusak) | replaced (Ganti HP) | lost (HP hilang) | other (Lainnya, isi reason_text) */
                'reason' => ['required', 'string', 'in:'.implode(',', array_keys(self::UNBIND_REASONS))],
                'reason_text' => ['nullable', 'string', 'max:200', 'required_if:reason,other'],
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'Karyawan wajib dipilih',
            'employee_id.exists' => 'Karyawan tidak ditemukan',
            'username.regex' => 'Username minimal memuat satu huruf dan tanpa spasi',
            'password.required' => 'Kata sandi wajib diisi',
            'password.min' => 'Kata sandi minimal 8 karakter',
            'employee_ids.required' => 'Pilih minimal satu karyawan',
            'reason.required' => 'Alasan wajib dipilih',
            'reason.in' => 'Alasan tidak dikenal',
            'reason_text.required_if' => 'Tulis alasannya',
        ];
    }

    /** Alasan lepas ikatan sebagai teks, mis. "Ganti HP" atau "Lainnya: dipinjam saudara". */
    public function unbindReason(): string
    {
        $label = self::UNBIND_REASONS[$this->input('reason')];
        $text = trim((string) $this->input('reason_text'));

        return $text === '' ? $label : "{$label}: {$text}";
    }
}
