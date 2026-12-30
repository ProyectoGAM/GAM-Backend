<?php

namespace App\Actions\Deliveries;

use App\DTO\AuditAndTraceability\AuditEntryData;
use App\Enums\Deliveries\DeliveryStatus;
use App\Enums\Deliveries\DeliveryStopStatus;
use App\Exceptions\Deliveries\DeliveryConflict;
use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Models\CustomersAndAccounts\Customer;
use App\Models\CustomersAndAccounts\CustomerOperation;
use App\Models\Deliveries\Delivery;
use App\Models\Deliveries\DeliveryOperationReview;
use App\Models\Deliveries\DeliveryStop;
use App\Models\User;
use App\Services\Deliveries\DeliveryEggAlerts;
use App\Services\Deliveries\DeliveryPricing;
use App\Services\Deliveries\DeliveryUnitBalance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ReceiveLateDeliveryOperationAction
{
    public function __construct(
        private DeliveryUnitBalance $balances,
        private DeliveryPricing $pricing,
        private DeliveryEggAlerts $alerts,
        private AuditRecorder $audit,
    ) {}

    public function accepts(Delivery $delivery): bool
    {
        return $delivery->status === DeliveryStatus::Completed && $delivery->automatic_close !== null;
    }

    /** @param array<string, mixed> $data @return array{delivery_review_id: int} */
    public function execute(Delivery $delivery, CustomerOperation $operation, Customer $customer, User $actor, array $data): array
    {
        $occurredAt = $data['occurred_at'] ?? null;
        if (! is_string($occurredAt) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $occurredAt)) {
            throw ValidationException::withMessages(['occurred_at' => 'Indicá la fecha y hora original de la operación con zona horaria.']);
        }
        $occurred = CarbonImmutable::parse($occurredAt);
        $cutoff = CarbonImmutable::parse($delivery->automatic_close['corte_en']);
        if ($occurred < $delivery->started_at || $occurred >= $cutoff) {
            throw new DeliveryConflict('La operación debe haber ocurrido durante el reparto y antes del corte de medianoche.');
        }

        unset($data['idempotency_key']);
        $snapshot = [
            'customer' => ['id' => $customer->public_id, 'name' => $customer->displayName(),
                'address' => $customer->address, 'latitude' => $customer->latitude, 'longitude' => $customer->longitude],
            'input' => $data,
        ];
        if ($operation->kind === 'delivery_stop') {
            $snapshot += $this->saleSnapshot($delivery, $customer, $occurred, $data);
        } else {
            $linkedSale = $this->validatePaymentLink($delivery, $customer, $occurred, $data);
            if ($linkedSale !== null) {
                $snapshot['linked_sale_id'] = $linkedSale->id;
            }
        }

        $operation->delivery_id = $delivery->id;
        $operation->customer_id = $customer->id;
        $review = new DeliveryOperationReview;
        $review->forceFill([
            'public_id' => (string) Str::ulid(), 'delivery_id' => $delivery->id, 'submission_id' => $operation->id,
            'status' => DeliveryOperationReview::PENDING, 'snapshot' => $snapshot,
            'occurred_at' => $occurred, 'received_at' => now(),
        ])->save();

        $this->audit->record(AuditEntryData::forSubject(
            subject: $review, actor: $actor, logName: 'deliveries', event: 'delivery_offline_operation_received',
            description: 'Operación tardía pendiente de revisión', operationId: $operation->operation_id, source: 'delivery',
            properties: ['subject_snapshot' => ['delivery_id' => $delivery->public_id, 'review_id' => $review->public_id,
                'kind' => $operation->kind, 'customer_id' => $customer->public_id, 'occurred_at' => $occurredAt,
                'received_at' => $review->received_at->toIso8601String()], 'result' => 'pending'],
            attributeChanges: ['old' => [], 'new' => ['status' => $review->status]],
        ));
        $this->alerts->automaticClosure($delivery);

        return ['delivery_review_id' => $review->id];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function saleSnapshot(Delivery $delivery, Customer $customer, CarbonImmutable $occurred, array $data): array
    {
        $hasPendingSale = $delivery->operationReviews()->where('status', DeliveryOperationReview::PENDING)
            ->whereHas('submission', fn ($query) => $query->where('kind', 'delivery_stop')->where('customer_id', $customer->id))
            ->exists();
        if ($hasPendingSale) {
            throw new DeliveryConflict('Ya hay una venta de este cliente pendiente de revisión en el reparto.');
        }
        foreach ($data['items'] as $index => $item) {
            if (! isset($item['egg_type_id'], $item['egg_color_id']) && ! isset($item['unit_price'])) {
                throw ValidationException::withMessages(["items.$index.unit_price" => 'Indicá el precio original capturado para la presentación sin variante.']);
            }
        }

        // Se congelan las líneas cargadas en la fecha declarada. La disponibilidad vigente se comprueba al aprobar.
        $delivery->loadMissing(['loads', 'stops']);
        $historical = clone $delivery;
        $historical->setRelation('loads', $delivery->loads->filter(fn ($load) => ($load->occurred_at ?? $load->created_at) <= $occurred));
        $historical->setRelation('stops', $delivery->stops->take(0));
        $historical->forceFill(['returned_quantity' => 0, 'returned_items' => null]);
        $allocation = $this->balances->allocate($historical, $data['items']);
        $priced = $this->pricing->calculate($allocation['items'], $data['items']);
        foreach ($priced['items'] as &$item) {
            if (! isset($item['load_line_id'])) {
                $item['default_unit_price'] = null;
            }
        }

        return ['sale' => ['quantity' => $allocation['quantity'], ...$priced]];
    }

    /** @param array<string, mixed> $data */
    private function validatePaymentLink(Delivery $delivery, Customer $customer, CarbonImmutable $occurred, array $data): ?DeliveryOperationReview
    {
        if (isset($data['delivery_stop_id'])) {
            $stop = $delivery->stops()->where('customer_id', $customer->id)->findOrFail($data['delivery_stop_id']);
            $this->assertValidPaymentStop($stop, $occurred);
        }
        if (! isset($data['venta_evento_id'])) {
            return null;
        }

        $sale = $delivery->operationReviews()
            ->whereHas('submission', fn ($query) => $query->where('kind', 'delivery_stop')->where('customer_id', $customer->id)
                ->where('idempotency_key', strtolower($data['venta_evento_id'])))
            ->first();
        if ($sale === null || $sale->status === DeliveryOperationReview::REJECTED || $occurred < $sale->occurred_at) {
            throw new DeliveryConflict('El cobro debe vincularse a una venta válida del mismo cliente y reparto registrada antes del cobro.');
        }

        return $sale;
    }

    public function assertValidPaymentStop(DeliveryStop $stop, CarbonImmutable $occurred): void
    {
        if ($stop->status !== DeliveryStopStatus::Delivered || $stop->accounting_status !== 'posted'
            || $stop->visited_at === null || $occurred < $stop->visited_at) {
            throw new DeliveryConflict('El cobro debe corresponder a una entrega confirmada anterior o simultánea.');
        }
    }
}
