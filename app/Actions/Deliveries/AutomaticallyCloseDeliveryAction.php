<?php

namespace App\Actions\Deliveries;

use App\Actions\Vehicles\CloseVehicleUsageAction;
use App\DTO\AuditAndTraceability\AuditEntryData;
use App\Enums\Deliveries\DeliveryStatus;
use App\Enums\Deliveries\DeliveryStopStatus;
use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Interfaces\Clock;
use App\Models\Deliveries\Delivery;
use App\Services\Deliveries\DeliveryEggAlerts;
use App\Services\Deliveries\DeliveryFinancialSummary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class AutomaticallyCloseDeliveryAction
{
    public function __construct(
        private DeliveryFinancialSummary $financialSummary,
        private DeliveryEggAlerts $alerts,
        private CloseVehicleUsageAction $closeVehicleUsage,
        private AuditRecorder $audit,
        private Clock $clock,
    ) {}

    public function execute(int $deliveryId, CarbonImmutable $cutoff): void
    {
        DB::transaction(function () use ($deliveryId, $cutoff): void {
            $delivery = Delivery::query()->whereKey($deliveryId)->lockForUpdate()->first();
            if ($delivery === null || $delivery->status !== DeliveryStatus::Active || $delivery->started_at >= $cutoff) {
                return;
            }

            $delivery->load(['stops', 'accountMovements.account.customer', 'vehicleUsage']);
            $delivered = (int) $delivery->stops->where('status', DeliveryStopStatus::Delivered)->sum('delivered_quantity');
            $closedAt = $this->clock->now();
            $snapshot = [
                'corte_en' => $delivery->started_at->setTimezone(Delivery::CLOSING_TIMEZONE)->addDay()->startOfDay()->toIso8601String(),
                'saldo_teorico' => $delivery->loaded_quantity - $delivered - $delivery->returned_quantity,
                'visitas_pendientes' => $delivery->stops->where('status', DeliveryStopStatus::Pending)->count(),
            ];
            $operationId = (string) Str::uuid();
            $delivery->forceFill([
                'status' => DeliveryStatus::Completed,
                'closed_at' => $closedAt,
                'financial_snapshot' => $this->financialSummary->execute($delivery),
                'automatic_close' => $snapshot,
            ])->save();

            if ($delivery->vehicleUsage !== null) {
                $this->closeVehicleUsage->closeForAutomaticDelivery($delivery->vehicleUsage, $closedAt, $operationId);
            }

            $this->audit->record(AuditEntryData::forSubject(
                subject: $delivery,
                actor: null,
                logName: 'deliveries',
                event: 'delivery_automatically_closed',
                description: 'Reparto cerrado automáticamente',
                properties: ['subject_snapshot' => [
                    'delivery_id' => $delivery->public_id,
                    'loaded_quantity' => $delivery->loaded_quantity,
                    'delivered_quantity' => $delivered,
                    'returned_quantity' => $delivery->returned_quantity,
                    ...$snapshot,
                ], 'result' => 'success'],
                attributeChanges: ['old' => ['status' => DeliveryStatus::Active->value], 'new' => [
                    'status' => DeliveryStatus::Completed->value, 'closed_at' => $closedAt->toIso8601String(), 'automatic_close' => $snapshot,
                ]],
                operationId: $operationId,
                source: 'scheduler',
            ));
            $this->alerts->automaticClosure($delivery);
        }, 3);
    }
}
