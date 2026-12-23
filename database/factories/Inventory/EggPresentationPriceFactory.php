<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggPresentationPrice;
use App\Models\Inventory\EggType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EggPresentationPrice> */
final class EggPresentationPriceFactory extends Factory
{
    public function definition(): array
    {
        return ['egg_presentation_id' => EggPresentation::factory(), 'egg_type_id' => EggType::factory(), 'egg_color_id' => EggColor::factory(), 'unit_price' => fake()->numberBetween(0, 1000)];
    }
}
