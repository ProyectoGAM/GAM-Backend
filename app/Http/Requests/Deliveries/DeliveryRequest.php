<?php

namespace App\Http\Requests\Deliveries;

use App\Models\Deliveries\Delivery;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

abstract class DeliveryRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    protected function variantRules(string $items = 'items', bool $allocation = false): array
    {
        $rules = [
            "$items.*.egg_type_id" => ["required_with:$items.*.egg_color_id", 'integer', 'min:1'],
            "$items.*.egg_color_id" => ["required_with:$items.*.egg_type_id", 'integer', 'min:1'],
        ];
        if ($allocation) {
            $rules["$items.*.load_line_id"] = ['sometimes', 'ulid'];
        }

        return $rules;
    }

    /** @return array<string, list<string>> */
    protected function returnRules(): array
    {
        $items = $this->input('returned_items');
        $limit = is_array($items) && count($items) > 20
            ? max(20, $this->delivery()->loads()->get(['items'])->sum(fn ($load) => count($load->items ?? [null])))
            : 20;

        return [
            'returned_quantity' => ['required_without:returned_items', 'prohibits:returned_items', 'integer', 'min:0', 'max:2147483647'],
            'returned_items' => ['required_without:returned_quantity', 'prohibits:returned_quantity', 'array', 'max:'.$limit],
            ...$this->variantRules('returned_items', true),
            'returned_items.*' => ['array:unit,amount,eggs_per_unit,egg_type_id,egg_color_id,load_line_id'],
            'returned_items.*.unit' => ['required', 'string', 'max:80'],
            'returned_items.*.amount' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/D'],
            'returned_items.*.eggs_per_unit' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'return_production_unit_id' => ['sometimes', 'nullable', 'integer', 'exists:production_units,id'],
        ];
    }

    public function actor(): User
    {
        /** @var User $actor */
        $actor = $this->user();

        return $actor;
    }

    public function delivery(): Delivery
    {
        /** @var Delivery $delivery */
        $delivery = $this->route('reparto');

        return $delivery;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->isMethod('GET')) {
            $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
        }
    }

    /** @return array<string, mixed> */
    public function attributesForAction(): array
    {
        return $this->validated();
    }

    /** @return array<string, list<string>> */
    protected function commandRules(): array
    {
        return ['idempotency_key' => ['required', 'uuid']];
    }

    public function idempotencyKey(): string
    {
        return (string) $this->validated('idempotency_key');
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function ($validator): void {
            foreach (array_keys($this->all()) as $key) {
                if (! array_key_exists($key, $validator->getRules())) {
                    $validator->errors()->add($key, 'El campo no está permitido en esta operación.');
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'idempotency_key.required' => 'El encabezado Idempotency-Key es obligatorio.',
            'idempotency_key.uuid' => 'El encabezado Idempotency-Key debe ser un UUID válido.',
        ];
    }
}
