<?php

namespace App\Console\Commands;

use App\Enums\Deliveries\DeliveryStatus;
use App\Interfaces\Clock;
use App\Jobs\CloseExpiredDeliveryJob;
use App\Models\Deliveries\Delivery;
use Illuminate\Console\Command;

final class CloseExpiredDeliveriesCommand extends Command
{
    protected $signature = 'repartos:cerrar-vencidos';

    protected $description = 'Encola el cierre de repartos activos anteriores a la medianoche de Montevideo';

    public function handle(Clock $clock): int
    {
        $cutoff = $clock->now()->setTimezone(Delivery::CLOSING_TIMEZONE)->startOfDay();

        $deliveries = Delivery::query()->select('id')
            ->where('status', DeliveryStatus::Active)
            ->where('started_at', '<', $cutoff->toIso8601String());

        foreach ($deliveries->lazyById(100) as $delivery) {
            CloseExpiredDeliveryJob::dispatch($delivery->id, $cutoff);
        }

        return self::SUCCESS;
    }
}
