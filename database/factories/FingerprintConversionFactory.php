<?php

namespace Database\Factories;

use App\Enums\FingerprintConversionStatus;
use App\Enums\FingerprintEmployeeGroup;
use App\Models\FingerprintConversion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Konversi finger print contoh untuk pengujian (bawaan: draf Casual Oktober 2026 satu bulan penuh, tanpa isi scan).
 *
 * @extends Factory<FingerprintConversion>
 */
class FingerprintConversionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'period' => '2026-10',
            'employee_category' => FingerprintEmployeeGroup::Casual,
            'sub_unit_id' => null,
            'status' => FingerprintConversionStatus::Draft,
            'file_name' => 'Daftar Catatan '.fake()->numerify('###').'.xlsx',
            'file_size' => 20480,
            'file_path' => 'fingerprint-conversions/'.fake()->uuid().'.xlsx',
            'file_period_start' => '2026-10-01',
            'file_period_end' => '2026-10-31',
            'printed_at' => '2026-11-01',
        ];
    }

    public function applied(): static
    {
        return $this->state(fn () => ['status' => FingerprintConversionStatus::Applied, 'applied_at' => now()]);
    }
}
