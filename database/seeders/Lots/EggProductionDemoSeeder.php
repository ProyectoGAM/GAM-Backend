<?php

namespace Database\Seeders\Lots;

use App\Actions\FarmStructure\CreatePoultryHouseAction;
use App\Actions\Inventory\EnsureEggStockAccountAction;
use App\Actions\Inventory\RecordManualEggStockAction;
use App\Actions\Lots\CorrectEggCollectionAction;
use App\Actions\Lots\CreateFlockAction;
use App\Actions\Lots\RecordEggCollectionAction;
use App\Models\FarmStructure\PoultryHouse;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\Inventory\EggStockCommand;
use App\Models\Lots\Breed;
use App\Models\Lots\EggCollection;
use App\Models\Lots\Flock;
use App\Models\Lots\FlockOperation;
use App\Models\ManagementPlans\PlanTemplate;
use App\Models\SuppliersAndCatalogs\Supplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class EggProductionDemoSeeder extends Seeder
{
    public function run(CreateFlockAction $flocks, RecordEggCollectionAction $collections, CorrectEggCollectionAction $corrections, RecordManualEggStockAction $manual, EnsureEggStockAccountAction $accounts, CreatePoultryHouseAction $createHouse): void
    {
        if (! app()->environment('local') && ! (app()->environment('production') && config('app.demo_db_reset_enabled'))) {
            return;
        }
        $actor = User::query()->where('email', config('auth.admin.email'))->firstOrFail();
        ProductionUnit::query()->each(function (ProductionUnit $unit) use ($accounts): void {
            $accounts->execute($unit);
        });
        $baseHouse = PoultryHouse::query()->where('normalized_name', 'galpón ponedoras')->firstOrFail();
        $unit = ProductionUnit::query()->findOrFail($baseHouse->production_unit_id);
        $house = PoultryHouse::query()->where('production_unit_id', $unit->id)->where('normalized_name', 'galpón ponedoras demo')->first();
        if ($house === null) {
            $house = $createHouse->execute($unit, ['name' => 'Galpón Ponedoras Demo', 'bird_capacity' => 300], $actor);
        }
        $accounts->execute($unit);
        $breed = Breed::query()->where('normalized_name', 'ponedoras demo')->firstOrFail();
        $supplier = Supplier::query()->orderBy('id')->firstOrFail();
        $template = PlanTemplate::query()->where('name', 'Plan inicial de manejo (demo)')->firstOrFail();
        $created = $this->onceFlock($actor, 901, fn (string $key): FlockOperation => $flocks->execute([
            'code' => 'DEMO-EGG-PROD', 'breed_id' => $breed->id, 'supplier_id' => $supplier->id,
            'poultry_house_id' => $house->id, 'initial_quantity' => 120,
            'entry_date' => now(config('lots.timezone'))->toDateString(), 'idempotency_key' => $key,
            'plan_template_id' => $template->public_id, 'plan_template_version' => 1,
        ], $actor, 'seeder'));
        $flock = Flock::query()->where('public_id', $created->result['flock']['public_id'])->firstOrFail();

        $first = $this->onceFlock($actor, 902, fn (string $key): FlockOperation => $collections->execute($flock, ['quantity' => 4000, 'occurred_at' => now(config('lots.timezone'))->toIso8601String(), 'idempotency_key' => $key], $actor, 'seeder'));
        $collection = EggCollection::query()->where('public_id', $first->result['collection']['public_id'])->firstOrFail();
        $this->onceFlock($actor, 903, fn (string $key): FlockOperation => $corrections->execute($collection, ['version' => $collection->version, 'quantity' => 400, 'correction_reason' => 'Corrección de digitación demo.', 'idempotency_key' => $key], $actor, source: 'seeder'));
        $this->onceEggStock($actor, 904, fn (string $key): array => $manual->execute($unit, ['quantity' => 100, 'reason' => 'Ingreso manual demo.', 'idempotency_key' => $key], $actor, source: 'seeder'));
        $this->onceEggStock($actor, 905, fn (string $key): array => $manual->execute($unit, ['quantity' => 20, 'type' => 'distribution_preparation', 'reason' => 'Preparación de reparto demo.', 'idempotency_key' => $key], $actor, -1, 'distribution_preparation', 'seeder'));
        $this->onceEggStock($actor, 906, fn (string $key): array => $manual->execute($unit, ['quantity' => 3, 'type' => 'loss', 'reason' => 'Rotura demo.', 'idempotency_key' => $key], $actor, -1, 'loss', 'seeder'));

        $this->seedSantaClaraHistory($unit, $flock, $template, $actor, $createHouse, $flocks, $collections);
    }

    private function seedSantaClaraHistory(
        ProductionUnit $unit,
        Flock $reference,
        PlanTemplate $template,
        User $actor,
        CreatePoultryHouseAction $createHouse,
        CreateFlockAction $flocks,
        RecordEggCollectionAction $collections,
    ): void {
        $timezone = config('lots.timezone');
        // The existing demo flock fixes the reference date across reruns.
        $anchor = CarbonImmutable::parse($reference->entry_date->toDateString(), $timezone)->startOfDay();
        $originalTestNow = Carbon::getTestNow();

        try {
            DB::transaction(function () use ($unit, $reference, $template, $actor, $createHouse, $flocks, $collections, $anchor): void {
                $house = PoultryHouse::query()->where('production_unit_id', $unit->id)
                    ->where('normalized_name', 'galpón postura histórica demo')->first();
                $house ??= $createHouse->execute($unit, [
                    'name' => 'Galpón Postura Histórica Demo',
                    'bird_capacity' => 240,
                ], $actor);

                $admission = $anchor->subWeeks(29);
                Carbon::setTestNow($admission->setTime(12, 0));
                $created = $this->onceFlock($actor, 1000, fn (string $key): FlockOperation => $flocks->execute([
                    'code' => 'DEMO-EGG-SANTA-CLARA-HIST',
                    'breed_id' => $reference->breed_id,
                    'origin' => 'Historial de postura de Santa Clara (demo)',
                    'plan_template_id' => $template->public_id,
                    'plan_template_version' => 1,
                    'poultry_house_id' => $house->id,
                    'initial_quantity' => 240,
                    'entry_date' => $admission->toDateString(),
                    'idempotency_key' => $key,
                ], $actor, 'seeder'));
                $flock = Flock::query()->where('public_id', $created->result['flock']['public_id'])->firstOrFail();

                // Offsets sum to zero: average 177 eggs/day, comparable to El Ombú.
                $offsets = [
                    -5, 8, -10, 3, 12, -7, 1, -3, 6, -12,
                    9, -1, 5, -8, 4, 10, -4, -9, 7, -6,
                    2, -11, 11, -2, 3, -9, 6, 9, -3, -6,
                ];

                foreach ($offsets as $index => $offset) {
                    $occurredAt = $anchor->subDays(30 - $index)->setTime(13, 0);
                    Carbon::setTestNow($occurredAt);
                    $this->onceFlock($actor, 1001 + $index, fn (string $key): FlockOperation => $collections->execute($flock, [
                        'quantity' => 177 + $offset,
                        'occurred_at' => $occurredAt->toIso8601String(),
                        'notes' => 'Recolección de demostración de Santa Clara.',
                        'idempotency_key' => $key,
                    ], $actor, 'seeder'));
                }
            });
        } finally {
            Carbon::setTestNow($originalTestNow);
        }
    }

    /** @param Closure(string): FlockOperation $create */
    private function onceFlock(User $actor, int $number, Closure $create): FlockOperation
    {
        $key = '00000000-0000-4000-8600-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT);

        return FlockOperation::query()->where('created_by', $actor->id)->where('idempotency_key', $key)->first() ?? $create($key);
    }

    /** @param Closure(string): array<string, mixed> $create */
    private function onceEggStock(User $actor, int $number, Closure $create): array
    {
        $key = '00000000-0000-4000-8700-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT);
        $existing = EggStockCommand::query()->where('created_by', $actor->id)->where('idempotency_key', $key)->first();

        return $existing === null ? $create($key) : $existing->result;
    }
}
