<?php

namespace App\Services\Deliveries;

use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggType;
use App\Services\Inventory\EggPresentationPriceResolver;
use App\ValueObjects\Money;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DeliveryLoadUnits
{
    public function __construct(private readonly EggPresentationPriceResolver $prices) {}

    public function options(): array
    {
        return [
            'egg_types' => EggType::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'egg_colors' => EggColor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ];
    }

    private function snapshot(EggPresentation $unit, array $item, int|string $index): array
    {
        if (! isset($item['egg_type_id'])) {
            return [];
        }
        $type = EggType::query()->find($item['egg_type_id']);
        $color = EggColor::query()->find($item['egg_color_id']);
        if (! $type?->is_active || ! $color?->is_active) {
            throw ValidationException::withMessages(["items.$index.egg_type_id" => 'Seleccioná un tipo y color de huevo activos.']);
        }
        $price = $this->prices->resolve($unit, $type, $color);
        if ($price['unit_price'] === null) {
            throw ValidationException::withMessages(["items.$index.unit" => 'La variante no tiene un precio configurado.']);
        }

        return [...$price, 'egg_type_name' => $type->name, 'egg_color_name' => $color->name,
            'load_line_id' => (string) Str::ulid()];
    }

    /** @return list<array{id:string,label:string,category:string,eggs_per_unit:int}> */
    public function catalog(): array
    {
        return EggPresentation::query()->orderBy('id')->get()->map(fn (EggPresentation $unit): array => [
            'id' => $unit->code, 'label' => $unit->name, 'category' => $unit->category,
            'eggs_per_unit' => $unit->eggs_per_unit, 'default_unit_price' => $unit->default_unit_price,
            'currency' => Money::CURRENCY,
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{quantity:int,items:list<array<string,mixed>>}
     */
    public function calculate(array $data): array
    {
        if (! isset($data['items'])) {
            $quantity = (int) $data['quantity'];

            return ['quantity' => $quantity, 'items' => [[
                'unit' => 'huevo', 'label' => 'Huevos', 'category' => 'huevos', 'amount' => (string) $quantity,
                'eggs_per_unit' => 1, 'eggs' => $quantity,
            ]]];
        }

        $total = 0;
        $items = [];
        foreach ($data['items'] as $index => $item) {
            $unit = EggPresentation::query()->where('code', $item['unit'])->first();
            if ($unit === null || (int) $item['eggs_per_unit'] !== $unit->eggs_per_unit) {
                throw ValidationException::withMessages([
                    "items.$index.eggs_per_unit" => 'La equivalencia cambió. Actualizá las unidades antes de guardar esta carga.',
                ]);
            }

            $amount = (string) $item['amount'];
            if (! preg_match('/^\d{1,10}(?:\.\d{1,3})?$/D', $amount)) {
                throw ValidationException::withMessages(["items.$index.amount" => 'Cantidad inválida. Usá hasta tres decimales.']);
            }
            [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
            $thousandths = (int) $whole * 1000 + (int) str_pad($fraction, 3, '0');
            if ($thousandths > intdiv(2147483647 * 1000, $unit->eggs_per_unit)) {
                throw ValidationException::withMessages(['items' => 'La carga supera el máximo de huevos permitido.']);
            }
            $eggsScaled = $thousandths * $unit->eggs_per_unit;
            if ($thousandths === 0 || $eggsScaled % 1000 !== 0) {
                throw ValidationException::withMessages(["items.$index.amount" => 'La cantidad debe equivaler a huevos enteros.']);
            }
            $eggs = intdiv($eggsScaled, 1000);
            $total += $eggs;
            if ($total > 2147483647) {
                throw ValidationException::withMessages(['items' => 'La carga supera el máximo de huevos permitido.']);
            }
            $items[] = [
                ...$this->snapshot($unit, $item, $index),
                'unit' => $item['unit'], 'label' => $unit->name, 'category' => $unit->category, 'amount' => $amount,
                'eggs_per_unit' => $unit->eggs_per_unit, 'eggs' => $eggs,
            ];
        }

        return ['quantity' => $total, 'items' => $items];
    }
}
