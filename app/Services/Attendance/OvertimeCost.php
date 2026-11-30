<?php

namespace App\Services\Attendance;

use App\Enums\EmployeeCategory;
use App\Models\Employee;
use App\Models\OvertimeSetting;
use Illuminate\Support\Carbon;

/**
 * BIAYA LEMBUR satu karyawan pada satu tanggal (desain v2 Bagian C & D). SATU rumus untuk semua endpoint, angka dari
 * Pengaturan Lembur (tidak di-hardcode), sama dengan overtimePay() di front end dan DwPay:
 *
 *   tarif_dasar_per_jam = round(gaji_pokok ÷ hourly_divisor)         gaji pokok = skema upah aktif pada tanggal lembur
 *   jam_dibayar         = min(jam, 1) × first_hour_multiplier + max(jam − 1, 0) × pengali jam ke-2 dst.
 *                         (Casual & Daily Worker: first_hour_multiplier untuk semua jam; Tetap & PKWT: next_hour_multiplier)
 *   biaya               = round_to(tarif × jam_dibayar, rounding)
 *   durasi disetujui    = dibulatkan ke BAWAH per time_step_minutes
 *
 * Tanpa skema upah pada tanggal itu = semua angka null.
 */
class OvertimeCost
{
    public function __construct(private OvertimeSetting $settings) {}

    public static function make(): self
    {
        return new self(OvertimeSetting::current());
    }

    public function settings(): OvertimeSetting
    {
        return $this->settings;
    }

    /** Menit dibulatkan ke bawah per kelipatan waktu (mis. 30 menit). */
    public function roundDownMinutes(int $minutes): int
    {
        $step = max((int) $this->settings->time_step_minutes, 1);

        return intdiv(max($minutes, 0), $step) * $step;
    }

    public function baseSalary(Employee $employee, Carbon|string $date): ?int
    {
        $employee->loadMissing('wageSchemes');
        $scheme = $employee->wageSchemeOn(Carbon::parse($date));

        return $scheme === null ? null : (int) $scheme->base_salary;
    }

    public function hourlyRate(?int $baseSalary): ?int
    {
        if ($baseSalary === null || (float) $this->settings->hourly_divisor <= 0) {
            return null;
        }

        return (int) round($baseSalary / (float) $this->settings->hourly_divisor);
    }

    public function cost(?int $baseSalary, int $minutes, ?EmployeeCategory $category): ?int
    {
        return $this->calculation($baseSalary, $minutes, $category)['total'];
    }

    /**
     * Rincian hitungan untuk tampilan "Perhitungan".
     *
     * @return array{base_salary: ?int, hourly_divisor: float, hourly_rate: ?int, first_hour: array{hours: float, multiplier: float, amount: ?int}, next_hours: array{hours: float, multiplier: float, amount: ?int}, total_before_rounding: ?int, total: ?int}
     */
    public function calculation(?int $baseSalary, int $minutes, ?EmployeeCategory $category): array
    {
        $rate = $this->hourlyRate($baseSalary);
        $hours = max($minutes, 0) / 60;
        $first = min($hours, 1);
        $next = max($hours - 1, 0);
        $firstMultiplier = (float) $this->settings->first_hour_multiplier;
        $nextMultiplier = $this->settings->nextHourMultiplierFor($category);
        $raw = $rate === null ? null : $rate * ($first * $firstMultiplier + $next * $nextMultiplier);
        $step = max((int) $this->settings->rounding, 1);

        return [
            'base_salary' => $baseSalary,
            'hourly_divisor' => (float) $this->settings->hourly_divisor,
            'hourly_rate' => $rate,
            'first_hour' => ['hours' => round($first, 2), 'multiplier' => $firstMultiplier, 'amount' => $rate === null ? null : (int) round($rate * $first * $firstMultiplier)],
            'next_hours' => ['hours' => round($next, 2), 'multiplier' => $nextMultiplier, 'amount' => $rate === null ? null : (int) round($rate * $next * $nextMultiplier)],
            'total_before_rounding' => $raw === null ? null : (int) round($raw),
            'total' => $raw === null ? null : (int) (round($raw / $step) * $step),
        ];
    }
}
