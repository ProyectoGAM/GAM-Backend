<?php

namespace App\Queries\Deliveries;

use App\Models\Deliveries\Delivery;
use App\Models\Deliveries\DeliveryOperationReview;

final readonly class ShowDeliveryQuery
{
    public function execute(Delivery $delivery): Delivery
    {
        return Delivery::query()
            ->withCount(['operationReviews as pending_operation_reviews_count' => fn ($query) => $query->where('status', DeliveryOperationReview::PENDING)])
            ->with([
                'driver:id,name',
                'productionUnit:id,name,latitude,longitude',
                'loads.productionUnit:id,name,latitude,longitude',
                'returnProductionUnit:id,name,latitude,longitude',
                'stops',
                'stopCorrections',
                'accountMovements.account.customer', 'accountMovements.operation', 'accountMovements.delivery', 'accountMovements.reversal', 'accountMovements.original',
                'latestLocation',
                'vehicleUsage.fuelEntries',
                'locations' => fn ($query) => $query->orderBy('captured_at')->limit(500),
            ])
            ->findOrFail($delivery->getKey());
    }
}
