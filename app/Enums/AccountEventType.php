<?php

namespace App\Enums;

/** Kejadian di riwayat akun karyawan (user_account_events.event), tampil di detail Akun & Perangkat. */
enum AccountEventType: string
{
    use HasValues;

    case Created = 'created';
    case FirstLoginBound = 'first_login_bound';
    case PasswordReset = 'password_reset';
    case DeviceUnbound = 'device_unbound';
    case TokensRevoked = 'tokens_revoked';
    case Activated = 'activated';
    case Deactivated = 'deactivated';
    case UsernameChanged = 'username_changed';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Akun dibuat',
            self::FirstLoginBound => 'Login pertama, HP diikat',
            self::PasswordReset => 'Kata sandi direset',
            self::DeviceUnbound => 'Ikatan HP dilepas',
            self::TokensRevoked => 'Token dicabut',
            self::Activated => 'Akun diaktifkan',
            self::Deactivated => 'Akun dinonaktifkan',
            self::UsernameChanged => 'Username diubah',
        };
    }
}
