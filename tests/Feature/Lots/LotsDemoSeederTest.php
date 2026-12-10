<?php

namespace Tests\Feature\Lots;

use App\Actions\Lots\UpdateFlockAction;
use App\Models\Lots\EggCollection;
use App\Models\Lots\Flock;
use App\Models\Lots\FlockOperation;
use App\Models\SuppliersAndCatalogs\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LocalDemoDataSeeder;
use Database\Seeders\Lots\LotsDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class LotsDemoSeederTest extends LotsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    // Flujo: la carga general local incluye ejemplos coherentes del ciclo de Lotes.
    public function test_local_database_seed_includes_lots_and_is_repeatable(): void
    {
        // Preparación: cambia sólo el ambiente de aplicación, conservando la base aislada.
        $this->app->instance('env', 'local');

        // Mutación: ejecuta la misma entrada que usa migrate --seed en desarrollo.
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-LOT-A', 'current_quantity' => 70, 'status' => 'active', 'is_grouped' => false]);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-LOT-B', 'initial_quantity' => 40, 'current_quantity' => 48, 'is_grouped' => true]);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-LOT-C', 'current_quantity' => 0, 'status' => 'finished', 'is_grouped' => false]);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-LOT-D', 'current_quantity' => 25, 'status' => 'quarantined', 'is_grouped' => false]);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-LOT-E', 'current_quantity' => 40, 'status' => 'active', 'is_grouped' => true]);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-LOT-F', 'current_quantity' => 0, 'status' => 'finished', 'is_grouped' => false]);
        $this->assertDatabaseHas('flocks', ['code' => 'DEMO-EGG-PROD', 'current_quantity' => 120, 'status' => 'active', 'is_grouped' => false]);
        $this->assertDatabaseHas('flocks', ['code' => 'LOT-EGG-TEST', 'current_quantity' => 229]);
        $this->assertDatabaseHas('flocks', ['code' => 'LOT-PESAJE-TEST', 'current_quantity' => 120]);
        $this->assertDatabaseHas('flocks', ['code' => 'LOT-FEED-TEST', 'current_quantity' => 120]);
        $this->assertDatabaseCount('flocks', 12);
        $history = Flock::query()->where('code', 'DEMO-EGG-SANTA-CLARA-HIST')->sole();
        $this->assertSame(240, $history->current_quantity);
        $collections = EggCollection::query()->where('flock_id', $history->id)
            ->where('occurred_at', '<', now(config('lots.timezone'))->startOfDay())->orderBy('occurred_at')->get();
        $this->assertCount(30, $collections);
        $this->assertSame(5310, $collections->sum('quantity'));
        $today = now(config('lots.timezone'))->startOfDay();
        $todayTotals = EggCollection::query()->where('status', 'recorded')
            ->where('occurred_at', '>=', $today->toIso8601String())
            ->where('occurred_at', '<', $today->copy()->addDay()->toIso8601String())
            ->selectRaw('production_unit_id, sum(quantity) as total')
            ->groupBy('production_unit_id')->pluck('total', 'production_unit_id');
        $this->assertSame(177, (int) $todayTotals[$history->production_unit_id]);
        $ombu = Flock::query()->where('code', 'LOT-EGG-TEST')->sole();
        $this->assertSame(188, (int) $todayTotals[$ombu->production_unit_id]);
        $this->assertCount(30, $collections->map(fn (EggCollection $entry): string => $entry->occurred_at
            ->setTimezone(config('lots.timezone'))->toDateString())->unique());
        $this->assertSame([], DB::table('flocks')->select('poultry_house_id')->whereIn('status', ['active', 'quarantined'])->groupBy('poultry_house_id')->havingRaw('COUNT(*) > 1')->pluck('poultry_house_id')->all());
        // Verificación: la demo conserva las operaciones actuales sin recrear suministros retirados.
        $this->assertSame(429, FlockOperation::query()
            ->where('idempotency_key', 'not like', '6eca0000-0000-4000-8000-%')
            ->where('idempotency_key', 'not like', 'defe0000-0000-4000-8000-%')->count());
        $this->assertSame(0, FlockOperation::query()->where('command', 'management-plans.feed.record')->count());
        $this->assertDatabaseCount('feed_supplies', 0);
        $this->assertDatabaseMissing('products', ['kind' => 'finished_feed']);
        $product = Product::query()->where('system_key', 'generic_egg')->firstOrFail();
        $this->assertDatabaseMissing('products', ['sku' => 'HUEVO-LOTES-DEMO']);
        $before = Flock::query()->orderBy('id')->get()->toArray();
        $operationsBefore = FlockOperation::query()->orderBy('id')->get()->toArray();
        $auditCount = DB::table('activity_log')->where('log_name', 'lots')->count();

        // Mutación: repetir la carga general no reinicia los lotes ni duplica huevos.
        $this->seed(LocalDemoDataSeeder::class);
        $this->assertSame($before, Flock::query()->orderBy('id')->get()->toArray());
        $this->assertSame($auditCount, DB::table('activity_log')->where('log_name', 'lots')->count());
        $this->assertDatabaseCount('flock_operations', count($operationsBefore));
        $this->assertSame($operationsBefore, FlockOperation::query()->orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('feed_supplies', 0);
        $this->assertDatabaseMissing('products', ['kind' => 'finished_feed']);
        $this->assertSame([], DB::table('flocks')->select('poultry_house_id')->whereIn('status', ['active', 'quarantined'])->groupBy('poultry_house_id')->havingRaw('COUNT(*) > 1')->pluck('poultry_house_id')->all());

        // Consulta los saldos tras repetir la carga, con los 90 huevos devueltos en El Ombú.
        $this->assertSame(15163.0, (float) DB::table('stock_balances')->where('product_id', $product->id)->sum('on_hand_quantity'));
        $this->assertSame(0, DB::table('activity_log')->where('log_name', 'lots')->where('source', '<>', 'seeder')->count());
    }

    // Flujo: el seeder del módulo no sobrescribe modificaciones manuales posteriores.
    public function test_reseeding_preserves_user_edits_and_operation_dates(): void
    {
        // Preparación: carga la demo y modifica uno de sus lotes mediante su Action.
        $this->app->instance('env', 'local');
        $this->seed(DatabaseSeeder::class);
        $flock = Flock::query()->where('code', 'DEMO-LOT-A')->firstOrFail();
        $actor = User::query()->where('email', config('auth.admin.email'))->firstOrFail();
        $this->app->make(UpdateFlockAction::class)->execute($flock, [
            'version' => $flock->version, 'notes' => 'Conservar observación del operador', 'idempotency_key' => (string) Str::uuid(),
        ], $actor);
        $before = FlockOperation::query()->orderBy('id')->get()->toArray();
        $this->travel(1)->days();

        // Mutación: resembrar al día siguiente sólo reconoce operaciones ya realizadas.
        $this->seed(LotsDemoSeeder::class);
        $this->assertSame('Conservar observación del operador', $flock->fresh()->notes);
        $this->assertSame($before, FlockOperation::query()->orderBy('id')->get()->toArray());
    }

    // Flujo: la carga de demostración nunca se ejecuta fuera del ambiente local.
    public function test_demo_seeder_is_disabled_in_production(): void
    {
        // Preparación: simula producción sin referencias demo en la base de pruebas.
        $this->assertDatabaseCount('flocks', 0);
        $this->app->instance('env', 'production');

        // Mutación: el seeder sale antes de consultar o crear datos locales.
        $this->app->call([new LotsDemoSeeder, 'run']);
        $this->assertDatabaseCount('flocks', 0);
        $this->assertDatabaseCount('flock_operations', 0);
    }
}
