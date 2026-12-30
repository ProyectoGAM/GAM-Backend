<?php

namespace App\Jobs;

use App\Actions\Deliveries\AutomaticallyCloseDeliveryAction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CloseExpiredDeliveryJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $deliveryId, public readonly CarbonImmutable $cutoff) {}

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(AutomaticallyCloseDeliveryAction $close): void
    {
        $close->execute($this->deliveryId, $this->cutoff);
    }
}
