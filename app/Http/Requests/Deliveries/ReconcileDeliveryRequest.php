<?php

namespace App\Http\Requests\Deliveries;

use App\Actions\Deliveries\ReconcileDeliveryAction;

final class ReconcileDeliveryRequest extends DeliveryRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ReconcileDeliveryAction::allows($this->actor());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            ...$this->commandRules(),
            ...$this->returnRules(),
            'motivo_diferencia' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
