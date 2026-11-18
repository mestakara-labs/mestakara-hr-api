<?php

namespace App\Support;

use App\Models\Holiday;
use Illuminate\Support\Carbon;

/**
 * HARI KERJA untuk batas waktu (mis. tindak lanjut curhat 2 hari kerja): Senin–Jumat, bukan tanggal di master Hari Libur.
 */
final class WorkingDays
{
    /** Waktu $days hari kerja setelah $from (jam yang sama). */
    public static function add(Carbon $from, int $days): Carbon
    {
        $holidays = Holiday::query()
            ->whereDate('date', '>', $from->toDateString())
            ->whereDate('date', '<=', $from->copy()->addDays($days * 3 + 14)->toDateString())
            ->pluck('date')
            ->map(fn ($date) => Carbon::parse($date)->toDateString())
            ->flip();

        $result = $from->copy();
        $added = 0;
        while ($added < $days) {
            $result->addDay();
            if (! $result->isWeekend() && ! isset($holidays[$result->toDateString()])) {
                $added++;
            }
        }

        return $result;
    }
}
