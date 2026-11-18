<?php

namespace App\Http\Controllers\Api\V1\Mobile\Concerns;

use App\Models\User;
use App\Services\Mobile\MobileCapabilities;
use App\Support\Mobile\MobileException;

/** Fitur layanan mandiri tahap 2 hanya untuk can_self_service (Aturan Pengajuan, bawaan Karyawan Casual). */
trait RequiresSelfService
{
    protected function ensureSelfService(User $user): void
    {
        if (! app(MobileCapabilities::class)->of($user->employee)['self_service']) {
            throw new MobileException(403, 'Layanan mandiri belum tersedia untuk status kepegawaian Anda.', 'not_allowed');
        }
    }
}
