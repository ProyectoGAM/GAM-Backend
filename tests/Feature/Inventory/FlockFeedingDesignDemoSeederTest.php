<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory\FeedBalance;
use App\Models\Inventory\FeedConsumption;
use App\Models\Inventory\FeedConsumptionCorrection;
use App\Models\Inventory\FeedConsumptionMovement;
use App\Models\Inventory\FeedRecipe;
use App\Models\Inventory\FlockFeedingChange;
use App\Models\Lots\Flock;
use App\Models\ManagementPlans\FlockPlan;
use App\Models\ManagementPlans\FlockPlanActivity;
use App\Models\ManagementPlans\ManualPractice;
use App\Models\ManagementPlans\RationChange;
use App\Models\ManagementPlans\VaccinationApplication;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Inventory\FlockFeedingDesignDemoSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class FlockFeedingDesignDemoSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    // Flujo: crea el lote con manejos vinculados y consumos reales sin duplicar historia al repetir otro día.
    public function test_local_fixture_has_management_and_feeding_records_and_preserves_them_on_retry(): void
    {
        // Preparación: carga las dependencias demo en una base aislada y fija el reloj local.
        $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00', 'America/Montevideo'));
        $this->app->instance('env', 'local');
        Storage::fake('local');

        // Mutación: la entrada general incluye el fixture con las Actions y auditorías de negocio.
        $this->seed(DatabaseSeeder::class);
        $flock = Flock::query()->where('code', 'LOT-FEED-TEST')->firstOrFail();
        $this->assertSame(120, $flock->current_quantity);
        $this->assertSame('2026-10-01', $flock->entry_date->toDateString());
        $this->assertSame('2026-10-14 12:00', now('America/Montevideo')->format('Y-m-d H:i'));
        $this->assertDatabaseHas('poultry_houses', ['id' => $flock->poultry_house_id, 'bird_capacity' => 120]);
        $plan = FlockPlan::query()->where('flock_id', $flock->id)->firstOrFail();
        $activities = FlockPlanActivity::query()->whereHas('revision', fn ($query) => $query->where('flock_plan_id', $plan->id));
        $this->assertSame(7, $activities->count());
        $this->assertSame(4, $activities->where('type', 'ration_change')->count());
        $this->assertSame(2, ManualPractice::query()->where('flock_id', $flock->id)->whereNotNull('plan_activity_id')->count());
        $this->assertSame(1, VaccinationApplication::query()->where('flock_id', $flock->id)->whereNotNull('plan_activity_id')->count());
        $this->assertSame(1, RationChange::query()->where('flock_id', $flock->id)->whereNotNull('plan_activity_id')->count());
        $this->assertSame(['automatic', 'manual', 'automatic'], FlockFeedingChange::query()->where('flock_id', $flock->id)->orderBy('id')->pluck('mode')->all());

        // Consulta: comprueba cada jornada, la compensación y el débito neto de las tres recetas.
        $consumptions = FeedConsumption::query()->where('flock_id', $flock->id)->orderBy('consumption_date')->get();
        $this->assertSame([4800, 4800, 4800, 7200, 8500, 8500, 7200, 9600, 9600, 9600, 11400, 11400, 11400], $consumptions->pluck('quantity_grams')->all());
        $recipes = FeedRecipe::query()->pluck('idempotency_key', 'id');
        $this->assertSame([
            ...array_fill(0, 7, '01a133e2-061b-4a40-820a-93a472c6dc60'),
            ...array_fill(0, 3, '6e5dffcd-5f35-49db-a431-c71c59d9230c'),
            ...array_fill(0, 3, '25e2ed88-56cf-4d6f-a9a7-79a3b8f56b04'),
        ], $consumptions->map(fn (FeedConsumption $consumption) => $recipes[$consumption->feed_recipe_id])->all());
        $corrected = $consumptions->firstWhere('quantity_grams', 8500);
        $this->assertSame(8500, $corrected->effective()['quantity_grams']);
        $this->assertDatabaseHas('feed_consumption_corrections', ['feed_consumption_id' => $consumptions->get(5)->id, 'quantity_grams' => 8200]);
        $this->assertSame(14, FeedConsumptionMovement::query()->whereIn('feed_consumption_id', $consumptions->modelKeys())->count());
        $this->assertSame(-108500, (int) FeedConsumptionMovement::query()->whereIn('feed_consumption_id', $consumptions->modelKeys())->sum('delta_grams'));
        $this->assertSame(13, DB::table('activity_log')->where('event', 'feed_consumption_recorded')->whereIn('subject_id', $consumptions->modelKeys())->count());

        // Mutación: repetir otro día conserva saldos, auditoría y registros modificables por el usuario.
        $before = [
            FeedConsumption::query()->get()->toArray(), FeedConsumptionCorrection::query()->get()->toArray(),
            FeedConsumptionMovement::query()->get()->toArray(), FlockFeedingChange::query()->get()->toArray(),
            FeedBalance::query()->get()->toArray(), DB::table('activity_log')->count(),
            ManualPractice::query()->count(), RationChange::query()->count(), VaccinationApplication::query()->count(),
        ];
        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00', 'America/Montevideo'));
        $this->seed(FlockFeedingDesignDemoSeeder::class);
        $this->assertSame($before, [
            FeedConsumption::query()->get()->toArray(), FeedConsumptionCorrection::query()->get()->toArray(),
            FeedConsumptionMovement::query()->get()->toArray(), FlockFeedingChange::query()->get()->toArray(),
            FeedBalance::query()->get()->toArray(), DB::table('activity_log')->count(),
            ManualPractice::query()->count(), RationChange::query()->count(), VaccinationApplication::query()->count(),
        ]);
        $this->assertSame(1, Flock::query()->where('code', 'LOT-FEED-TEST')->count());
    }

    // Flujo: el fixture no modifica producción cuando la demo de despliegue está apagada.
    public function test_fixture_is_skipped_in_production_without_demo_enabled(): void
    {
        // Preparación: simula producción sin dependencias y con la opción de demo apagada.
        $this->assertDatabaseCount('flocks', 0);
        $this->app->instance('env', 'production');
        config(['app.demo_db_reset_enabled' => false]);

        // Mutación: invoca el seeder con sus dependencias sin la confirmación de Artisan en producción.
        $this->app->call([new FlockFeedingDesignDemoSeeder, 'run']);
        $this->assertDatabaseMissing('flocks', ['code' => 'LOT-FEED-TEST']);
        $this->assertDatabaseCount('flock_feeding_changes', 0);
    }
}
