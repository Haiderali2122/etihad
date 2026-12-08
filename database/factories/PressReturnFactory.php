<?php

namespace Database\Factories;

use App\Enums\PrintColour;
use App\Models\PressReturn;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PressReturn>
 */
class PressReturnFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'press_name' => 'Al-Noor Press',
            'returned_on' => today(),
            'book_name' => fake()->words(2, true),
            'form_numbers' => '1-4',
            'rims' => 50,
            'colour' => PrintColour::SingleColour,
            'waste_percent' => 2,
            'waste_rims' => 1,
        ];
    }
}
