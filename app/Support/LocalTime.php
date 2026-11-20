<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * JAM DINDING UNIT (config hr.timezone, bawaan Asia/Jakarta).
 *
 * Kolom jam absensi & jadwal (attendance_events.occurred_at, attendance_days.clock_in_at, schedules.planned_start, ...)
 * menyimpan jam dinding unit TANPA zona. Kolom timestamp sistem (created_at, bound_at, ...) tetap memakai zona aplikasi.
 *
 *   LocalTime::now()                         jam dinding saat ini (untuk disimpan ke kolom jam absensi)
 *   LocalTime::fromIso('...T07:52:18+07:00') jam dinding dari waktu ISO kiriman HP
 *   LocalTime::iso($wallClock)               jam dinding → ISO 8601 dengan offset unit (untuk API mobile)
 *   LocalTime::isoInstant($timestamp)        timestamp sistem → ISO 8601 dengan offset unit
 */
final class LocalTime
{
    public static function zone(): string
    {
        return (string) config('hr.timezone', 'Asia/Jakarta');
    }

    /** Jam dinding saat ini, tanpa zona (zona objek = zona aplikasi supaya tersimpan apa adanya). */
    public static function now(): Carbon
    {
        return Carbon::parse(Carbon::now(self::zone())->format('Y-m-d H:i:s'));
    }

    public static function today(): Carbon
    {
        return self::now()->startOfDay();
    }

    /**
     * Waktu ISO → jam dinding unit tanpa zona. Offset di teks (mis. +07:00 / Z) dihormati; teks TANPA offset dianggap
     * jam dinding unit (bukan UTC), supaya HP yang lupa mengirim offset tidak bergeser 7 jam.
     */
    public static function fromIso(string $value): Carbon
    {
        return Carbon::parse(Carbon::parse($value, self::zone())->setTimezone(self::zone())->format('Y-m-d H:i:s'));
    }

    /** Jam dinding (tanpa zona) → ISO 8601 dengan offset unit, mis. 2026-11-03T07:52:18+07:00. */
    public static function iso(?Carbon $wallClock): ?string
    {
        if ($wallClock === null) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d H:i:s', $wallClock->format('Y-m-d H:i:s'), self::zone())->toIso8601String();
    }

    /** Timestamp sistem (zona aplikasi) → ISO 8601 dengan offset unit. */
    public static function isoInstant(?Carbon $timestamp): ?string
    {
        return $timestamp?->copy()->setTimezone(self::zone())->toIso8601String();
    }

    /** Jam dinding unit dari timestamp sistem (mis. received_at → tanggal terima). */
    public static function wallClockOf(Carbon $timestamp): Carbon
    {
        return Carbon::parse($timestamp->copy()->setTimezone(self::zone())->format('Y-m-d H:i:s'));
    }
}
