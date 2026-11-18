<?php

namespace App\Enums;

/**
 * Status akun di web Akun & Perangkat (dihitung, tidak disimpan):
 *   inactive          akun dinonaktifkan
 *   never_logged_in   belum pernah login di aplikasi (belum ada perangkat)
 *   awaiting_device   ikatan HP sudah dilepas, belum login lagi
 *   active            terikat ke satu HP
 */
enum MobileAccountStatus: string
{
    use HasValues;

    case Active = 'active';
    case NeverLoggedIn = 'never_logged_in';
    case AwaitingDevice = 'awaiting_device';
    case Inactive = 'inactive';
}
