<?php

namespace App\Http\Requests\Deliveries;

use App\Actions\Deliveries\ReviewLateDeliveryOperationAction;

final class ListDeliveryOperationReviewsRequest extends DeliveryRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && ReviewLateDeliveryOperationAction::allows($this->actor());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'estado' => ['sometimes', 'in:pending,approved,rejected'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
