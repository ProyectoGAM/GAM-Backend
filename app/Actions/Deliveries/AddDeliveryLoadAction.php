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
use App\Models\Deliveries\DeliveryLoad;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\User;
use App\Services\Deliveries\DeliveryEggAlerts;
use App\Services\Deliveries\DeliveryLoadUnits;
use App\Services\Deliveries\DeliveryUnitBalance;
use App\Services\IdentityAndAccess\AccessControl;
use App\Services\Inventory\EggPresentationCatalog;
use Illuminate\Support\Facades\DB;

final readonly class AddDeliveryLoadAction
{
    public function __construct(
        private RecordEggStockTransactionAction $stock,
        private AuditRecorder $audit,
        private DeliveryLoadUnits $units,
        private EggPresentationCatalog $catalog,
        private DeliveryUnitBalance $balances,
        private DeliveryEggAlerts $eggAlerts,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(Delivery $delivery, User $actor, array $data, string $idempotencyKey): Delivery
    {
        $requestHash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($delivery, $actor, $data, $idempotencyKey, $requestHash): Delivery {
            $actor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            app(AccessControl::class)->assertCurrentSession($actor);
            $locked = Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->driver_id !== $actor->getKey()) {
                throw new DeliveryConflict('No puedes cargar huevos en otro reparto.');
            }

            $existing = DeliveryLoad::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                $legacyData = $data;
                unset($legacyData['production_unit_id']);
                $legacyHash = hash('sha256', json_encode($legacyData, JSON_THROW_ON_ERROR));
                if ($existing->delivery_id !== $locked->getKey()
                    || $existing->type !== 'additional'
                    || ($existing->request_hash !== null && $existing->request_hash !== $requestHash
                        && ! ($existing->request_hash === $legacyHash && $existing->production_unit_id === $data['production_unit_id']))
                    || ($existing->request_hash === null && $existing->quantity !== ($data['quantity'] ?? null))) {
                    throw new DeliveryConflict('La clave de idempotencia ya fue utilizada con otros datos.');
                }

                return $this->load($locked);
            }
            if ($locked->status !== DeliveryStatus::Active) {
                throw new DeliveryConflict('El reparto ya está cerrado.');
            }
            // Una recarga debe leer todos sus precios antes o después de un alta concurrente.
            if (array_column($data['items'] ?? [], 'egg_type_id') !== []) {
                $this->catalog->lock();
            }
            $load = $this->units->calculate($data);
            if (array_column($load['items'], 'load_line_id') !== []) {
                $this->balances->assertCanClassify($locked);
            }
            $quantity = $load['quantity'];
            if ($quantity > 2147483647 - $locked->loaded_quantity) {
                throw new DeliveryConflict('La carga total supera el máximo permitido.');
            }

            $unit = ProductionUnit::query()->where('status', ProductionUnitStatus::Active)->whereKey($data['production_unit_id'])->lockForUpdate()->first();
            if ($unit === null) {
                throw new DeliveryConflict('La unidad productiva indicada no está operativa.');
            }
            $this->stock->execute(
                unit: $unit,
                type: 'distribution_preparation',
                quantity: $quantity,
                operationId: $idempotencyKey,
                actor: $actor,
                reason: 'Carga adicional del reparto '.$locked->public_id,
                referenceType: 'delivery',
                referenceId: $locked->public_id,
                sign: -1,
                source: 'delivery',
            );

            // TODO(Notas3/M13): integrar tipos comerciales y fechas de recolección.
            DeliveryLoad::query()->create([
                'delivery_id' => $locked->getKey(),
                'production_unit_id' => $unit->getKey(),
                'idempotency_key' => $idempotencyKey,
                'quantity' => $quantity,
                'items' => $load['items'],
                'request_hash' => $requestHash,
                'type' => 'additional',
                'occurred_at' => $data['occurred_at'] ?? now(),
                'created_by' => $actor->getKey(),
            ]);
            $locked->forceFill(['loaded_quantity' => $locked->loaded_quantity + $quantity])->save();

            $this->audit->record(AuditEntryData::forSubject(
                subject: $locked,
                actor: $actor,
                logName: 'deliveries',
                event: 'delivery_load_added',
                description: 'Carga adicional registrada',
                operationId: $idempotencyKey,
                source: 'delivery',
                properties: ['quantity' => $quantity, 'production_unit_id' => $unit->getKey(), 'result' => 'success'],
                upId: $unit->getKey(),
            ));

            $delivered = $locked->stops()->where('status', DeliveryStopStatus::Delivered)->sum('delivered_quantity');
            $this->eggAlerts->negativeDeliveryBalance($locked, $locked->loaded_quantity - (int) $delivered);

            return $this->load($locked);
        }, 3);
    }

    private function load(Delivery $delivery): Delivery
    {
        return $delivery->load(['driver:id,name', 'productionUnit:id,name,latitude,longitude', 'loads.productionUnit:id,name,latitude,longitude', 'returnProductionUnit:id,name,latitude,longitude', 'stops',
            'accountMovements.account.customer', 'accountMovements.operation', 'accountMovements.delivery', 'accountMovements.reversal', 'accountMovements.original', 'latestLocation']);
    }
}
