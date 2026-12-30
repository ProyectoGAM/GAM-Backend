<?php

namespace App\Actions\Deliveries;

use App\Actions\Inventory\RecordEggStockTransactionAction;
use App\DTO\AuditAndTraceability\AuditEntryData;
use App\Enums\Deliveries\DeliveryStatus;
use App\Enums\Deliveries\DeliveryStopStatus;
use App\Enums\FarmStructure\ProductionUnitStatus;
use App\Exceptions\Deliveries\DeliveryConflict;
use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Models\Deliveries\Delivery;
use App\Models\Deliveries\DeliveryOperationReview;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\User;
use App\Services\Deliveries\DeliveryEggAlerts;
use App\Services\Deliveries\DeliveryUnitBalance;
use App\Services\IdentityAndAccess\AccessControl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ReconcileDeliveryAction
{
    public function __construct(
        private AccessControl $access,
        private DeliveryUnitBalance $balances,
        private RecordEggStockTransactionAction $stock,
        private DeliveryEggAlerts $alerts,
        private AuditRecorder $audit,
    ) {}

    public static function allows(User $actor): bool
    {
        return ! $actor->usesDevicePin() && $actor->production_unit_id === null
            && $actor->hasRole('admin') && $actor->can('can_view_delivery_history');
    }

    /** @param array{returned_quantity?:int|string,returned_items?:list<array<string,mixed>>,return_production_unit_id?:int|string|null,motivo_diferencia?:string|null} $data */
    public function execute(Delivery $delivery, User $actor, array $data, string $idempotencyKey): Delivery
    {
        $items = $data['returned_items'] ?? null;
        $quantity = (int) ($data['returned_quantity'] ?? 0);
        $unitId = isset($data['return_production_unit_id']) ? (int) $data['return_production_unit_id'] : null;
        $reason = trim($data['motivo_diferencia'] ?? '');
        $requestHash = hash('sha256', json_encode([$items, $quantity, $unitId, $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($delivery, $actor, $items, $quantity, $unitId, $reason, $idempotencyKey, $requestHash): Delivery {
            $actor = $this->access->lockActor($actor);
            $this->access->assertCurrentSession($actor);
            if (! self::allows($actor)) {
                throw new AuthorizationException;
            }

            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if ($delivery->status !== DeliveryStatus::Completed || $delivery->automatic_close === null) {
                throw new DeliveryConflict('Solo se pueden conciliar repartos cerrados automáticamente.');
            }
            $previous = $delivery->reconciliation;
            if ($previous !== null) {
                if ($previous['idempotency_key'] === $idempotencyKey && $previous['request_hash'] === $requestHash && $previous['actor_id'] === $actor->id) {
                    return $delivery;
                }
                if (! $delivery->needsPhysicalReconciliation() || $previous['idempotency_key'] === $idempotencyKey) {
                    throw new DeliveryConflict('El reparto ya fue conciliado con otros datos.');
                }
            }
            if ($delivery->operationReviews()->where('status', DeliveryOperationReview::PENDING)->exists()) {
                throw new DeliveryConflict('Revisá las ventas y los cobros pendientes antes de conciliar el reparto.');
            }

            $delivery->load(['loads', 'stops']);
            $delivered = (int) $delivery->stops->where('status', DeliveryStopStatus::Delivered)->sum('delivered_quantity');
            $expected = $delivery->loaded_quantity - $delivered;
            if ($quantity > 0 && $this->balances->classified($delivery)) {
                throw ValidationException::withMessages(['returned_items' => 'Detallá las líneas devueltas para conciliar un reparto con variantes.']);
            }
            $allocation = $items ? $this->balances->allocate($delivery, $items, confirmingPhysicalReturn: true) : null;
            $returned = $allocation['quantity'] ?? $quantity;
            if ($returned > $delivery->loaded_quantity) {
                throw ValidationException::withMessages(['returned_quantity' => 'La devolución física supera la cantidad originalmente cargada.']);
            }
            $returnedItems = $allocation['items'] ?? null;
            if ($previous !== null && ($delivery->returned_quantity !== $returned || $delivery->return_production_unit_id !== $unitId
                || $this->returnLines($delivery->returned_items) != $this->returnLines($returnedItems))) {
                throw new DeliveryConflict('Confirmá el recuento físico ya registrado para revisar el saldo luego de la venta tardía.');
            }

            $delivery->forceFill([
                'returned_quantity' => $returned,
                'returned_items' => $returnedItems,
                'return_production_unit_id' => $unitId,
            ]);
            $difference = $expected - $returned;
            $lineDifference = $allocation !== null && collect($this->balances->summarize($delivery)['rows'])
                ->contains(fn (array $row): bool => $row['remaining_amount'] !== '0');
            if (($difference !== 0 || $lineDifference) && $reason === '') {
                throw ValidationException::withMessages(['motivo_diferencia' => 'Justificá la diferencia entre el saldo teórico y la devolución física.']);
            }

            $operationId = (string) Str::uuid();
            if ($previous === null) {
                $this->recordReturn($delivery, $actor, $returned, $unitId, $operationId);
            }
            $result = [
                'registrada_en' => now()->toIso8601String(),
                'saldo_teorico' => $expected,
                'diferencia' => $difference,
                'diferencia_por_linea' => $lineDifference,
                'motivo_diferencia' => $reason !== '' ? $reason : null,
            ];
            $delivery->forceFill(['reconciliation' => [
                ...$result, 'actor_id' => $actor->id, 'idempotency_key' => $idempotencyKey, 'request_hash' => $requestHash,
            ]])->save();

            $this->audit->record(AuditEntryData::forSubject(
                subject: $delivery,
                actor: $actor,
                logName: 'deliveries',
                event: 'delivery_reconciled',
                description: 'Reparto conciliado',
                properties: ['subject_snapshot' => ['delivery_id' => $delivery->public_id, ...$delivery->automatic_close], 'result' => 'success'],
                attributeChanges: ['old' => ['reconciliation' => $previous === null ? null : [
                    'saldo_teorico' => $previous['saldo_teorico'], 'diferencia' => $previous['diferencia'],
                    'motivo_diferencia' => $previous['motivo_diferencia'], 'requires_review' => true,
                ], 'returned_quantity' => $previous === null ? 0 : $returned], 'new' => [
                    'reconciliation' => $result,
                    'returned_quantity' => $returned,
                    'returned_items' => $returnedItems,
                    'return_production_unit_id' => $unitId,
                ]],
                operationId: $operationId,
                source: 'delivery',
            ));
            $this->alerts->automaticClosure($delivery);

            return $delivery;
        }, 3);
    }

    /** @param list<array<string, mixed>>|null $items @return array<string, array<string, mixed>> */
    private function returnLines(?array $items): array
    {
        return collect($items ?? [])->keyBy(fn (array $item): string => $item['load_line_id']
            ?? $item['unit'].'|'.$item['eggs_per_unit'])->all();
    }

    private function recordReturn(Delivery $delivery, User $actor, int $returned, ?int $unitId, string $operationId): void
    {
        if ($returned === 0) {
            if ($unitId !== null) {
                throw ValidationException::withMessages(['return_production_unit_id' => 'Indicá una UP de destino solo si hubo devolución física.']);
            }

            return;
        }

        $unit = $unitId !== null && $this->balances->canReturnTo($delivery, $unitId)
            ? ProductionUnit::query()->where('status', ProductionUnitStatus::Active)->whereKey($unitId)->lockForUpdate()->first()
            : null;
        if ($unit === null) {
            throw ValidationException::withMessages(['return_production_unit_id' => 'Seleccioná una UP operativa de origen para registrar la devolución física.']);
        }

        $this->stock->execute(
            unit: $unit,
            type: 'distribution_return',
            quantity: $returned,
            operationId: $operationId,
            actor: $actor,
            reason: 'Devolución física por conciliación del reparto '.$delivery->public_id,
            referenceType: 'delivery',
            referenceId: $delivery->public_id,
            source: 'delivery',
        );
    }
}
