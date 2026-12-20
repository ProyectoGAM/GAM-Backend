<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\EggType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EggType> */
final class EggTypeFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->unique()->uuid()];
    }
}
