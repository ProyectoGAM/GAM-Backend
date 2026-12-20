<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\EggColor;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EggColor> */
final class EggColorFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->uuid()];
    }
}
