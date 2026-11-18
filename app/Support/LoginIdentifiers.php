<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * KEUNIKAN PENGENAL LOGIN (PRD 5 "Identitas login", 8.2).
 *
 * Email, NIK, No. Registrasi, dan username harus unik di antara SEMUA akun, lintas kolom, tanpa membedakan huruf
 * besar/kecil. Contoh: username "c-0112" ditolak kalau No. Registrasi akun lain "C-0112". Indeks unik database hanya
 * menjaga satu kolom; layanan ini menjaga lintas kolom. Dipakai saat akun dibuat/diubah dan saat data karyawan diubah.
 *
 *   LoginIdentifiers::conflicts(['username' => 'siti.rahma', 'email' => 'siti@x.id'], $ignoreUserId)
 *     -> ['username' => 'Username "siti.rahma" sudah dipakai akun lain']
 */
final class LoginIdentifiers
{
    public const FIELDS = ['email', 'nik', 'registration_number', 'username'];

    /** Username: minimal satu huruf, tanpa spasi, maksimal 50 karakter. */
    public const USERNAME_PATTERN = '/^(?=.*\pL)\S{1,50}$/u';

    private const LABELS = [
        'email' => 'Email',
        'nik' => 'NIK',
        'registration_number' => 'No. Registrasi',
        'username' => 'Username',
    ];

    /**
     * Pengenal yang bertabrakan dengan akun lain: [isian => pesan]. Nilai kosong dilewati.
     *
     * @param  array<string, string|null>  $values  [isian => nilai], isian dari FIELDS
     * @return array<string, string>
     */
    public static function conflicts(array $values, ?string $ignoreUserId = null): array
    {
        $errors = [];
        foreach ($values as $field => $value) {
            if ($value === null || trim($value) === '') {
                continue;
            }
            if (self::isTaken($value, $ignoreUserId)) {
                $errors[$field] = self::LABELS[$field].' "'.trim($value).'" sudah dipakai akun lain';
            }
        }

        return $errors;
    }

    /** Nilai ini sudah dipakai sebagai pengenal APA PUN oleh akun lain? */
    public static function isTaken(string $value, ?string $ignoreUserId = null): bool
    {
        $lower = mb_strtolower(trim($value));

        return User::query()
            ->when($ignoreUserId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreUserId))
            ->where(function (Builder $query) use ($lower) {
                foreach (self::FIELDS as $field) {
                    $query->orWhereRaw("LOWER({$field}) = ?", [$lower]);
                }
            })
            ->exists();
    }

    /** Pengenal yang paling mudah diketik untuk petunjuk login: username, No. Registrasi, NIK, lalu email. */
    public static function hint(User $user): ?string
    {
        return $user->username ?? $user->registration_number ?? $user->nik ?? $user->email;
    }

    /** Akun punya minimal satu pengenal login? */
    public static function hasAny(array $values): bool
    {
        foreach (self::FIELDS as $field) {
            if (isset($values[$field]) && trim((string) $values[$field]) !== '') {
                return true;
            }
        }

        return false;
    }
}
