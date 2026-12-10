<?php

namespace Tests\Feature\Lots;

use App\Enums\Notifications\OperationalAlertType;
use App\Models\Lots\Flock;
use App\Models\Notifications\OperationalAlert;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class DefenseDemoAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_five_minute_cycle_keeps_only_the_three_demo_alerts(): void
    {
        $this->travelTo(now('America/Montevideo')->setTime(23, 50));
        $this->app->instance('env', 'local');
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);

        for ($i = 0; $i < 2; $i++) {
            foreach ([
                'alimentacion:evaluar-cobertura', 'alimentacion:evaluar-revision-manual',
                'manejo:evaluar-sanidad', 'manejo:evaluar-tareas', 'lotes:evaluar-recolecciones-diarias',
                'galpones:evaluar-capacidad', 'inventario:evaluar-minimos', 'inventario:evaluar-stock-huevos',
                'vehiculos:evaluar-intervenciones', 'vehiculos:evaluar-documentos',
            ] as $command) {
                $this->artisan($command)->assertSuccessful();
            }

            $open = OperationalAlert::query()->whereNull('resolved_at')->get();
            $this->assertSame(['daily_egg_collection_missing' => 2, 'vehicle_maintenance_due' => 1],
                $open->groupBy(fn (OperationalAlert $alert): string => $alert->type->value)->sortKeys()
                    ->map(fn ($alerts): int => $alerts->count())->all());
            $flockIds = $open->where('type', OperationalAlertType::DailyEggCollectionMissing)->pluck('entity_id');
            $this->assertSame(['DEMO-FEEDING', 'LOT-FEED-TEST'], Flock::query()
                ->whereIn('public_id', $flockIds)->orderBy('code')->pluck('code')->all());
            $this->assertDatabaseHas('app_notifications', ['source_key' => 'local-inbox-welcome']);
            $this->travel(15)->minutes();
        }
    }
}
