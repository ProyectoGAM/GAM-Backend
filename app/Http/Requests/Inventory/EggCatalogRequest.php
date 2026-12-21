<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class EggCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('admin') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function rules(): array
    {
        $id = ['required', 'integer', 'min:1', 'max:9223372036854775807'];

        $price = ['unit_price' => ['required', 'integer:strict', 'min:0', 'max:2147483647']];

        return match ($this->method()) {
            'POST' => $this->routeIs('api.v1.egg-prices.create') ? $price : ['name' => ['required', 'string', 'max:160']],
            'PATCH' => ['name' => ['required_without:is_active', 'string', 'max:160'], 'is_active' => ['sometimes', 'boolean']],
            'PUT' => $price,
            'GET', 'HEAD' => $this->routeIs('api.v1.egg-prices.resolve') ? ['egg_type_id' => $id, 'egg_color_id' => $id] : [],
            default => [],
        };
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff_key($this->all(), $validator->getRules()) as $field => $value) {
                $validator->errors()->add($field, 'El campo no está permitido en esta operación.');
            }
        }];
    }

    public function attributes(): array
    {
        return ['name' => 'nombre', 'is_active' => 'estado', 'egg_type_id' => 'tipo de huevo', 'egg_color_id' => 'color de huevo', 'unit_price' => 'precio en pesos uruguayos enteros'];
    }
}
