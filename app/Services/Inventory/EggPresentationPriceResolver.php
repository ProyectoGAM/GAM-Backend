<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InventoryConflict;
use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggType;
use App\ValueObjects\Money;

final class EggPresentationPriceResolver
{
    public function combination(EggType $type, EggColor $color): array
    {
        if (! $type->is_active || ! $color->is_active) {
            throw new InventoryConflict('El tipo o el color de huevo está inactivo.');
        }

        return ['egg_type_id' => $type->id, 'egg_color_id' => $color->id];
    }

    public function resolve(EggPresentation $presentation, EggType $type, EggColor $color): array
    {
        if ($presentation->trashed()) {
            throw new InventoryConflict('La presentación ya no está disponible.');
        }
        $key = $this->combination($type, $color);
        $specific = $presentation->prices()->where($key)->value('unit_price');
        $base = $presentation->default_unit_price;

        return ['presentation_id' => $presentation->code, ...$key, 'default_unit_price' => $base, 'unit_price' => $specific ?? $base, 'price_source' => $specific !== null ? 'specific' : ($base !== null ? 'base' : 'unconfigured'), 'currency' => Money::CURRENCY];
    }
}
