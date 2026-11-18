<?php

namespace App\Support\Mobile;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Error API mobile dengan kode khusus, dirender sebagai { message, code, data } (lihat bootstrap/app.php).
 *
 *   throw new MobileException(403, 'Satu akun hanya untuk satu HP. ...', 'device_bound');
 */
class MobileException extends HttpException
{
    public function __construct(int $status, string $message, public readonly string $errorCode, public readonly mixed $data = null)
    {
        parent::__construct($status, $message);
    }
}
