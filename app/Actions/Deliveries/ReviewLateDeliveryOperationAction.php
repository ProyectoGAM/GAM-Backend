<?php

namespace App\Actions\Deliveries;

use App\DTO\AuditAndTraceability\AuditEntryData;
use App\Enums\Deliveries\DeliveryStopStatus;
use App\Exceptions\Deliveries\DeliveryConflict;
use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Models\CustomersAndAccounts\Customer;
use App\Models\CustomersAndAccounts\CustomerOperation;
use App\Models\Deliveries\Delivery;
use App\Models\Deliveries\DeliveryOperationReview;
use App\Models\Deliveries\DeliveryStop;
use App\Models\User;
use App\Services\CustomersAndAccounts\CustomerAccountLedger;
use App\Services\CustomersAndAccounts\CustomerAmounts;
use App\Services\CustomersAndAccounts\CustomerOperationRunner;
use App\Services\Deliveries\DeliveryEggAlerts;
use App\Services\Deliveries\DeliveryUnitBalance;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final readonly class ReviewLateDeliveryOperationAction
{
    public function __construct(
        private CustomerOperationRunner $operations,
        private RecordDeliveryStopAction $stops,
        private ReceiveLateDeliveryOperationAction $late,
        private CustomerAccountLedger $ledger,
        private DeliveryUnitBalance $balances,
        private DeliveryEggAlerts $alerts,
        private AuditRecorder $audit,
    ) {}

    public static function allows(User $actor): bool
    {
        return ReconcileDeliveryAction::allows($actor) && $actor->can('adjust', Customer::class);
    }

    public function execute(Delivery $delivery, string $publicId, User $actor, string $key, bool $approve, ?string $reason): DeliveryOperationReview
    {
        if (! self::allows($actor)) {
            throw new AuthorizationException;
        }
        $reason = filled($reason) ? trim($reason) : null;
        if (! $approve && $reason === null) {
            throw ValidationException::withMessages(['motivo' => 'Indicá el motivo del rechazo.']);
        }
        $decision = $this->operations->run(CustomerOperation::DELIVERY_OFFLINE_REVIEW, $key, [
            'delivery' => $delivery->public_id, 'review' => $publicId, 'approve' => $approve, 'reason' => $reason,
        ], $actor, 'adjust', function (CustomerOperation $decision, User $actor) use ($delivery, $publicId, $approve, $reason): array {
            if (! self::allows($actor)) {
                throw new AuthorizationException;
            }
            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $review = $delivery->operationReviews()->with('submission')->where('public_id', $publicId)->lockForUpdate()->firstOrFail();
            if (! $this->late->accepts($delivery) || $review->status !== DeliveryOperationReview::PENDING) {
                throw new DeliveryConflict('La operación tardía ya fue revisada o no pertenece a un cierre automático.');
            }
            $review->forceFill([
                'status' => $approve ? DeliveryOperationReview::APPROVED : DeliveryOperationReview::REJECTED,
                'decision_id' => $decision->id, 'decision_reason' => $reason, 'reviewed_at' => now(),
            ])->save();
            $decision->customer_id = $review->submission->customer_id;
            $decision->delivery_id = $delivery->id;
            $result = ['delivery_review_id' => $review->id];
            if ($approve) {
                $customer = Customer::query()->whereKey($decision->customer_id)->lockForUpdate()->firstOrFail();
                $result += $review->submission->kind === 'delivery_stop'
                    ? $this->approveSale($delivery, $review, $decision, $customer, $actor)
                    : $this->approvePayment($delivery, $review, $decision, $customer, $actor);
            }

            $this->audit->record(AuditEntryData::forSubject(
                subject: $review, actor: $actor, logName: 'deliveries',
                event: $approve ? 'delivery_offline_operation_approved' : 'delivery_offline_operation_rejected',
                description: $approve ? 'Operación tardía aprobada' : 'Operación tardía rechazada',
                operationId: $decision->operation_id, source: 'delivery',
                properties: ['subject_snapshot' => ['delivery_id' => $delivery->public_id, 'review_id' => $review->public_id,
                    'submission_id' => $review->submission->operation_id, 'occurred_at' => $review->occurred_at->toIso8601String(),
                    'reviewed_at' => $review->reviewed_at->toIso8601String()], 'result' => $review->status],
                attributeChanges: ['old' => ['status' => DeliveryOperationReview::PENDING],
                    'new' => ['status' => $review->status, 'reason' => $reason]],
            ));
            $this->alerts->automaticClosure($delivery);

            return $result;
        });

        return $delivery->operationReviews()->with(['submission', 'decision'])->findOrFail($decision->result['delivery_review_id']);
    }

    /** @return array{stop_id: int} */
    private function approveSale(Delivery $delivery, DeliveryOperationReview $review, CustomerOperation $decision, Customer $customer, User $actor): array
    {
        $sale = $review->snapshot['sale'];
        $data = $review->snapshot['input'];
        $availableStop = $this->stops->availableStop($delivery, $customer);
        if (DeliveryStop::query()->where('idempotency_key', $review->submission->idempotency_key)->exists()) {
            throw new DeliveryConflict('La clave de esta venta ya fue contabilizada.');
        }
        $delivery->load(['loads', 'stops']);
        $allocationBase = $delivery;
        if ($delivery->returned_quantity > 0 && $delivery->returned_items === null && ! $this->balances->classified($delivery)) {
            // Una devolución histórica sin líneas se comprueba por cantidad total.
            $allocationBase = clone $delivery;
            $allocationBase->returned_quantity = 0;
        }
        $this->balances->allocate($allocationBase, $sale['items']);
        $delivered = (int) $delivery->stops->where('status', DeliveryStopStatus::Delivered)->sum('delivered_quantity');
        if ($delivered + $sale['quantity'] + $delivery->returned_quantity > $delivery->loaded_quantity) {
            throw new DeliveryConflict('La venta no es compatible con las cantidades cargadas, entregadas y devueltas.');
        }
        if ($delivery->reconciliation !== null) {
            $delivery->forceFill(['reconciliation' => [...$delivery->reconciliation, 'requires_review' => true]])->save();
        }

        $stop = $this->stops->recordConfirmed($delivery, $decision, $customer, $actor, $availableStop, [
            'status' => 'delivered', 'customer_id' => $customer->id, 'accounting_status' => 'posted',
            'delivered_quantity' => $sale['quantity'], 'items' => $sale['items'], 'total_amount' => $sale['total_amount'],
            'visit_reason' => $data['visit_reason'] ?? null, 'notes' => $data['notes'] ?? null,
            'idempotency_key' => $review->submission->idempotency_key, 'request_hash' => $review->submission->request_hash,
            'visited_at' => $review->occurred_at,
        ], $review->snapshot['customer'], $data['payment']);

        return ['stop_id' => $stop->id];
    }

    /** @return array{movement_ids: list<int>} */
    private function approvePayment(Delivery $delivery, DeliveryOperationReview $review, CustomerOperation $decision, Customer $customer, User $actor): array
    {
        $data = $review->snapshot['input'];
        $stopId = $data['delivery_stop_id'] ?? null;
        if (isset($review->snapshot['linked_sale_id'])) {
            $sale = $delivery->operationReviews()->with('decision')->findOrFail($review->snapshot['linked_sale_id']);
            if ($sale->status !== DeliveryOperationReview::APPROVED || ! isset($sale->decision?->result['stop_id'])) {
                throw new DeliveryConflict('Para aprobar este cobro la venta vinculada debe estar aprobada.');
            }
            $stopId = $sale->decision->result['stop_id'];
        }
        if ($stopId !== null) {
            $stop = $delivery->stops()->where('customer_id', $customer->id)->findOrFail($stopId);
            $this->late->assertValidPaymentStop($stop, $review->occurred_at);
        }
        $amount = CustomerAmounts::decimal(CustomerAmounts::parse($data['amount'])->negated());
        $movement = $this->ledger->post($customer, $decision, $actor, 'payment', $amount, [
            'reason' => $data['reason'] ?? null, 'payment_method' => $data['payment_method'], 'payment_reference' => $data['payment_reference'] ?? null,
            'occurred_at' => $review->occurred_at, 'delivery_stop_id' => $stopId,
        ]);

        return ['movement_ids' => [$movement->id]];
    }
}
