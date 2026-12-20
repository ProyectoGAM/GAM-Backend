<?php

namespace App\Http\Requests\Deliveries;

final class CloseDeliveryRequest extends DeliveryRequest
{
    /** El cierre puede devolver líneas de varias cargas de veinte presentaciones. */
    private function returnLimit(): int
    {
        $items = $this->input('returned_items');
        if (! is_array($items) || count($items) <= 20) {
            return 20;
        }

        return max(20, $this->delivery()->loads()->get(['items'])->sum(fn ($load) => count($load->items ?? [null])));
    }

    public function authorize(): bool
    {
        return $this->user()?->can('can_update_own_deliveries')
            && $this->delivery()->driver_id === $this->user()?->getKey();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            ...$this->commandRules(),
            'pin' => ['required', 'string', 'regex:/\A[0-9]{4}\z/D'],
            'returned_quantity' => ['required_without:returned_items', 'prohibits:returned_items', 'integer', 'min:0', 'max:2147483647'],
            'returned_items' => ['required_without:returned_quantity', 'prohibits:returned_quantity', 'array', 'max:'.$this->returnLimit()],
            ...$this->variantRules('returned_items', true),
            'returned_items.*' => ['array:unit,amount,eggs_per_unit,egg_type_id,egg_color_id,load_line_id'],
            'returned_items.*.unit' => ['required', 'string', 'max:80'],
            'returned_items.*.amount' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/D'],
            'returned_items.*.eggs_per_unit' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'return_production_unit_id' => ['sometimes', 'nullable', 'integer', 'exists:production_units,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'odometer_km' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /** @return array<string, mixed> */
    public function attributesForAction(): array
    {
        $data = parent::attributesForAction();
        unset($data['pin']);
        if (isset($data['returned_quantity'])) {
            $data['returned_quantity'] = (int) $data['returned_quantity'];
        }

        return $data;
    }
}
