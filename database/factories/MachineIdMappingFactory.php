<?php

namespace Database\Factories;

use App\Enums\MachineIdMatchMethod;
use App\Models\Employee;
use App\Models\MachineIdMapping;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pasangan ID mesin contoh untuk pengujian (bawaan: dipilih manual ke karyawan baru).
 *
 * @extends Factory<MachineIdMapping>
 */
class MachineIdMappingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'machine_id' => fake()->unique()->numerify('9####'),
            'machine_name' => mb_strtoupper(mb_substr(fake()->name(), 0, 15)),
            'employee_id' => Employee::factory(),
            'match_method' => MachineIdMatchMethod::ManualPicked,
        ];
    }

    /** ID mesin diabaikan. */
    public function ignored(): static
    {
        return $this->state(fn () => ['employee_id' => null, 'match_method' => MachineIdMatchMethod::Ignored]);
    }
}
