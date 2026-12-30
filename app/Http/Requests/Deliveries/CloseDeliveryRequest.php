<?php

namespace App\Http\Requests\Deliveries;

final class CloseDeliveryRequest extends DeliveryRequest
{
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
            ...$this->returnRules(),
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
