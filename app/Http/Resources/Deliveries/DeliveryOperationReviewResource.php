<?php

namespace App\Http\Resources\Deliveries;

use App\Actions\Deliveries\ReviewLateDeliveryOperationAction;
use App\Models\Deliveries\DeliveryOperationReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DeliveryOperationReview */
final class DeliveryOperationReviewResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $admin = $request->user() !== null && ReviewLateDeliveryOperationAction::allows($request->user());

        return [
            'id' => $this->public_id,
            'tipo' => $this->submission->kind === 'delivery_stop' ? 'venta' : 'cobro',
            'estado' => $this->status,
            'evento_id' => $this->submission->idempotency_key,
            'ocurrida_en' => $this->occurred_at->toISOString(),
            'recibida_en' => $this->received_at->toISOString(),
            'revisada_en' => $this->reviewed_at?->toISOString(),
            'comprobante' => $this->when($admin, fn (): array => $this->snapshot),
            'motivo_revision' => $this->when($admin, $this->decision_reason),
            'operacion_decision_id' => $this->when($admin, fn (): ?string => $this->decision?->operation_id),
        ];
    }
}
