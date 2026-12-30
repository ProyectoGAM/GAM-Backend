<?php

namespace App\Http\Requests\Deliveries;

use App\Actions\Deliveries\ReviewLateDeliveryOperationAction;

final class ReviewLateDeliveryOperationRequest extends DeliveryRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ReviewLateDeliveryOperationAction::allows($this->actor());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            ...$this->commandRules(),
            'decision' => ['required', 'in:aprobar,rechazar'],
            'motivo' => ['nullable', 'required_if:decision,rechazar', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'motivo.required_if' => 'Indicá el motivo del rechazo.'];
    }
}
