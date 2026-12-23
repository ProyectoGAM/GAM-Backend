<?php

namespace Tests\Feature\Deliveries;

use App\Actions\Inventory\RecordEggStockTransactionAction;
use App\Models\CustomersAndAccounts\Customer;
use App\Models\Deliveries\Delivery;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\IdentityAndAccess\Role;
use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggType;
use App\Models\Notifications\AppNotification;
use App\Models\User;
use App\Models\Vehicles\Vehicle;
use App\Queries\Inventory\GetEggStockBalanceQuery;
use App\Services\IdentityAndAccess\PinHasher;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class DeliveryEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var array<string, string> */
    private array $vehiclesByCommand = [];

    public function test_itemized_return_can_include_all_lines_across_multiple_loads(): void
    {
        $item = $this->variant();
        $unit = ProductionUnit::factory()->create();
        $id = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id, 'items' => array_fill(0, 20, $item),
        ])->assertCreated()->json('data.id');
        $this->command('POST', "/repartos/$id/cargas", ['items' => [$item]])->assertOk();
        $rows = $this->getJson("/api/v1/repartos/$id")->assertOk()
            ->assertJsonCount(21, 'data.unit_balances.rows')->json('data.unit_balances.rows');
        $returns = array_map(fn (array $row) => [...$item, 'load_line_id' => $row['load_line_id']], $rows);
        $payload = ['returned_items' => $returns, 'return_production_unit_id' => $unit->id];
        $key = (string) Str::uuid();
        $this->command('POST', "/repartos/$id/cierre", $payload, $key)->assertOk()->assertJsonPath('data.returned_quantity', 630);
        $this->command('POST', "/repartos/$id/cierre", $payload, $key)->assertOk()->assertJsonCount(21, 'data.returned_items');
        $this->assertDatabaseCount('egg_stock_transactions', 3);
    }

    private function variant(): array
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);

        return ['unit' => 'maple', 'eggs_per_unit' => 30, 'amount' => '1',
            'egg_type_id' => EggType::factory()->create(['name' => '0'])->id,
            'egg_color_id' => EggColor::factory()->create(['name' => 'Blanco'])->id];
    }

    public function test_variant_sale_correction_and_return_keep_load_prices_and_identity(): void
    {
        $white = $this->variant();
        $brown = [...$white, 'egg_color_id' => EggColor::factory()->create(['name' => 'Colorado'])->id];
        $unit = ProductionUnit::factory()->create();
        $maple = EggPresentation::query()->where('code', 'maple')->firstOrFail();
        $price = $maple->prices()->create(['egg_type_id' => $white['egg_type_id'], 'egg_color_id' => $white['egg_color_id'], 'unit_price' => 330]);
        $this->getJson('/api/v1/repartos/unidades')->assertOk()->assertJsonCount(2, 'egg_colors')->assertJsonPath('egg_types.0.name', '0');
        $start = ['production_unit_id' => $unit->id, 'items' => [$white]];
        $key = (string) Str::uuid();
        $response = $this->command('POST', '/repartos', $start, $key)->assertCreated()
            ->assertJsonPath('data.loads.0.items.0.price_source', 'specific')
            ->assertJsonPath('data.loads.0.items.0.unit_price', 330);
        $id = $response->json('data.id');
        $line = $response->json('data.loads.0.items.0.load_line_id');
        $this->command('POST', '/repartos', $start, $key)->assertCreated()->assertJsonPath('data.loads.0.items.0.load_line_id', $line);
        $loadKey = (string) Str::uuid();
        $this->command('POST', "/repartos/$id/cargas", ['items' => [$brown]], $loadKey)->assertOk();
        $this->command('POST', "/repartos/$id/cargas", ['items' => [$brown]], $loadKey)->assertOk()->assertJsonPath('data.loaded_quantity', 60);

        // Simula cambios posteriores por fuera del catálogo bloqueado.
        $price->delete();
        $maple->update(['default_unit_price' => 999, 'eggs_per_unit' => 24]);
        EggColor::query()->whereKey($white['egg_color_id'])->update(['name' => 'Otro', 'is_active' => false]);
        $sale = ['client_reference' => '01K00000000000000000000001', 'status' => 'delivered'];
        $url = "/repartos/$id/entregas";
        foreach ([[...$white, 'egg_type_id' => 999999], [...$white, 'unit_price' => 1], [...$white, 'amount' => '2'], [...$brown, 'load_line_id' => $line],
            ['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]] as $invalid) {
            $this->command('POST', $url, $sale + ['items' => [$invalid]])->assertUnprocessable();
        }
        $event = (string) Str::uuid();
        $payload = $sale + ['items' => [$white, [...$brown, 'amount' => '0.5']]];
        $stop = $this->command('POST', $url, $payload, $event)->assertOk()->assertJsonPath('data.total_amount', '380.000')
            ->assertJsonPath('data.items.0.egg_color_name', 'Blanco')->assertJsonPath('data.items.0.unit_price', 330)
            ->assertJsonPath('data.items.1.price_source', 'base')->assertJsonPath('data.items.1.unit_price', 100)->json('data.id');
        $this->command('POST', $url, $payload, $event)->assertOk()->assertJsonPath('data.id', $stop);
        $this->command('POST', "$url/$stop/rectificaciones", ['version' => 1, 'motivo' => 'Recuento de maples', 'lineas' => [['indice' => 0, 'cantidad' => '0.5']]])
            ->assertOk()->assertJsonPath('data.despues.importe', '215.000');
        $this->assertDatabaseHas('customer_accounts', ['customer_id' => Customer::query()->where('public_id', $sale['client_reference'])->value('id'), 'balance' => '215.000']);
        $this->command('POST', "/repartos/$id/cierre", ['returned_quantity' => 30, 'return_production_unit_id' => $unit->id])->assertUnprocessable();
        $this->command('POST', "/repartos/$id/cierre", ['returned_items' => [$white], 'return_production_unit_id' => $unit->id])->assertUnprocessable();
        $this->command('POST', "/repartos/$id/cierre", ['returned_items' => [[...$white, 'amount' => '0.5'], [...$brown, 'amount' => '0.5']], 'return_production_unit_id' => $unit->id])
            ->assertOk()->assertJsonPath('data.returned_items.0.load_line_id', $line);
        $this->getJson("/api/v1/repartos/$id")->assertOk()->assertJsonPath('data.delivered_amount', '215.000')
            ->assertJsonCount(2, 'data.unit_balances.rows')->assertJsonPath('data.unit_balances.rows.0.remaining_amount', '0')
            ->assertJsonPath('data.unit_balances.rows.1.remaining_amount', '0');
    }

    public function test_unpriced_and_partial_variants_fail_but_an_explicit_zero_is_valid(): void
    {
        $item = [...$this->variant(), 'amount' => '0.5'];
        $maple = EggPresentation::query()->where('code', 'maple')->firstOrFail();
        $maple->update(['default_unit_price' => null]);
        $partial = $item;
        unset($partial['egg_type_id']);
        $this->command('POST', '/repartos', ['items' => [$partial]])->assertUnprocessable();
        $this->command('POST', '/repartos', ['items' => [$item]])->assertUnprocessable()->assertJsonValidationErrors('items.0.unit');
        $this->assertDatabaseCount('delivery_loads', 0);
        $this->command('POST', '/repartos', ['items' => [[...$item, 'egg_type_id' => 999999]]])->assertUnprocessable()->assertJsonValidationErrors('items.0.egg_type_id');
        $maple->prices()->create(['egg_type_id' => $item['egg_type_id'], 'egg_color_id' => $item['egg_color_id'], 'unit_price' => 0]);
        $id = $this->command('POST', '/repartos', ['items' => [$item]])->assertCreated()->json('data.id');
        $this->command('POST', "/repartos/$id/entregas", ['client_reference' => '01K00000000000000000000001', 'status' => 'delivered', 'items' => [$item]])
            ->assertOk()->assertJsonPath('data.total_amount', '0.000')->assertJsonPath('data.items.0.unit_price', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
    }

    public function test_new_specific_price_applies_only_to_subsequent_loads(): void
    {
        $item = $this->variant();
        $driver = auth()->user();
        $start = $this->command('POST', '/repartos', ['items' => [[...$item, 'amount' => '2']]])->assertCreated();
        $id = $start->json('data.id');
        $old = $start->json('data.loads.0.items.0.load_line_id');
        $sale = ['status' => 'delivered', 'items' => [[...$item, 'load_line_id' => $old]]];
        $url = "/repartos/$id/entregas";
        $this->command('POST', $url, $sale + ['client_reference' => '01K00000000000000000000001'])
            ->assertOk()->assertJsonPath('data.total_amount', '100.000');

        $admin = User::factory()->create();
        $admin->syncRoles([Role::findOrCreate('admin', 'web')]);
        Sanctum::actingAs($admin, ['api:access']);
        $this->postJson("/api/v1/inventario/presentaciones-huevos/maple/precios/{$item['egg_type_id']}/{$item['egg_color_id']}", ['unit_price' => 330])->assertCreated();

        Sanctum::actingAs($driver, ['api:access']);
        $this->command('POST', "/repartos/$id/cargas", ['items' => [$item]])->assertOk();
        $this->command('POST', $url, $sale + ['client_reference' => '01K00000000000000000000002'])
            ->assertOk()->assertJsonPath('data.total_amount', '100.000');
        $this->command('POST', $url, ['status' => 'delivered', 'items' => [$item], 'client_reference' => '01K00000000000000000000003'])
            ->assertOk()->assertJsonPath('data.total_amount', '330.000');
        $this->getJson("/api/v1/repartos/$id")->assertOk()->assertJsonPath('data.delivered_amount', '530.000');
    }

    public function test_price_ambiguity_requires_line_and_legacy_items_only_use_their_own_balance(): void
    {
        $item = $this->variant();
        $legacy = ['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30];
        $start = $this->command('POST', '/repartos', ['items' => [$item, $legacy]])->assertCreated();
        $id = $start->json('data.id');
        $line = $start->json('data.loads.0.items.0.load_line_id');
        EggPresentation::query()->where('code', 'maple')->update(['default_unit_price' => 250]);
        $this->command('POST', "/repartos/$id/cargas", ['items' => [$item]])->assertOk();
        $url = "/repartos/$id/entregas";
        $sale = ['client_reference' => '01K00000000000000000000001', 'status' => 'delivered'];
        $this->command('POST', $url, $sale + ['items' => [$item]])->assertUnprocessable()->assertJsonValidationErrors('items.0.load_line_id');
        $this->command('POST', $url, $sale + ['items' => [[...$legacy, 'amount' => '2']]])->assertUnprocessable();
        $this->command('POST', $url, $sale + ['items' => [[...$item, 'load_line_id' => $line], [...$legacy, 'unit_price' => 50]]])
            ->assertOk()->assertJsonPath('data.total_amount', '150.000');
        $this->command('POST', $url, ['client_reference' => '01K00000000000000000000002', 'status' => 'delivered', 'items' => [$item]])
            ->assertOk()->assertJsonPath('data.total_amount', '250.000');
    }

    /** @param list<string> $permissions */
    private function signIn(array $permissions): User
    {
        // Preparación: el reparto usa fichas persistentes; estos seis clientes son sólo fixtures de prueba.
        if (! Customer::query()->exists()) {
            $names = ['Almacén El Puente', 'Comercio La Plaza', 'Despensa Santa Rita', 'Mercado del Barrio', 'Autoservicio Norte', 'Kiosco La Estación'];
            foreach ($names as $index => $name) {
                Customer::factory()->withAccount()->create(['public_id' => '01K0000000000000000000000'.($index + 1), 'name' => $name]);
            }
        }
        // Preparación: configura precios de prueba, sin modificar datos de desarrollo.
        EggPresentation::query()->update(['default_unit_price' => 100]);
        config(['identity.pin.pepper' => 'test-only-temporary-value']);
        $user = User::factory()->create([
            'operation_pin_hash' => app(PinHasher::class)->hash('0007'),

            'pin_pepper_version' => config('identity.pin.pepper_version'),
            'pin_daily_window_started_at' => now(),
        ]);
        foreach ($permissions as $permission) {
            $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        Sanctum::actingAs($user, ['api:access']);

        return $user;
    }

    /** @param array<string, mixed> $payload */
    private function command(string $method, string $path, array $payload, ?string $key = null): TestResponse
    {
        $key ??= (string) Str::uuid();
        if ($method === 'POST' && $path === '/repartos' && ! isset($payload['vehicle_id'])) {
            $this->vehiclesByCommand[$key] ??= Vehicle::factory()->create()->public_id;
            $payload['vehicle_id'] = $this->vehiclesByCommand[$key];
        }
        if ($method === 'POST' && ! isset($payload['production_unit_id'])) {
            if ($path === '/repartos') {
                $payload['production_unit_id'] = ProductionUnit::query()->value('id') ?? ProductionUnit::factory()->create()->id;
            } elseif (str_ends_with($path, '/cargas')) {
                $reference = explode('/', $path)[2];
                $payload['production_unit_id'] = Delivery::query()->where('public_id', $reference)->value('production_unit_id');
            }
        }
        if ($method === 'POST' && ($path === '/repartos' || str_ends_with($path, '/cierre'))) {
            $payload = ['pin' => '0007', ...$payload];
        }

        if ($method === 'POST' && str_ends_with($path, '/entregas') && ($payload['status'] ?? '') === 'delivered') {
            $payload = ['accounting_version' => 2, 'client_event_id' => $key, 'payment' => ['amount' => '0.000'], ...$payload];
        }

        return $this->json($method, '/api/v1'.$path, $payload, [
            'Idempotency-Key' => $key,
        ]);
    }

    // Flujo: las cargas que dejan saldo negativo y la devolución al cierre generan avisos distintos.
    public function test_egg_alerts_follow_the_confirmed_loads_and_surplus(): void
    {
        // Preparación: distingue el acceso al stock local del acceso a un reparto con varias UP.
        $driver = $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $otherUnit = ProductionUnit::factory()->create();
        $supervisor = User::factory()->create();
        $localViewer = User::factory()->devicePin($otherUnit)->create();
        $history = Permission::findOrCreate('can_view_delivery_history', 'web');
        $inbox = Permission::findOrCreate('can_view_notifications', 'web');
        $eggStock = Permission::findOrCreate('can_view_egg_stock', 'web');
        $monitor = Permission::findOrCreate('can_monitor_deliveries', 'web');
        $supervisor->roles()->firstOrFail()->givePermissionTo($history, $monitor, $inbox, $eggStock);
        $localViewer->roles()->firstOrFail()->givePermissionTo($history, $inbox, $eggStock);

        // Request: el alta y su reintento dejan el saldo en -10 y un único aviso alto.
        $startKey = (string) Str::uuid();
        $start = ['production_unit_id' => $unit->id, 'quantity' => 10];
        $deliveryId = $this->command('POST', '/repartos', $start, $startKey)->assertCreated()->json('data.id');
        $this->command('POST', '/repartos', $start, $startKey)->assertCreated();
        $negative = AppNotification::query()->sole();
        $this->assertSame($supervisor->id, $negative->recipient_id);
        $this->assertSame($unit->id, $negative->production_unit_id);
        $this->assertStringContainsString('-10', $negative->message);

        // Request: una recarga en otra UP genera su propio aviso alto y conserva el alcance.
        $loadKey = (string) Str::uuid();
        $load = ['production_unit_id' => $otherUnit->id, 'quantity' => 5];
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $load, $loadKey)->assertOk();
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $load, $loadKey)->assertOk();
        $this->assertDatabaseHas('app_notifications', [
            'recipient_id' => $supervisor->id, 'production_unit_id' => $otherUnit->id,
            'type' => 'egg_stock_negative', 'urgency' => 'alto', 'entity_id' => (string) $otherUnit->id,
        ]);
        $this->assertDatabaseHas('app_notifications', [
            'recipient_id' => $localViewer->id, 'production_unit_id' => $otherUnit->id, 'type' => 'egg_stock_negative',
        ]);
        $this->assertDatabaseCount('app_notifications', 3);

        // Request: un cierre rechazado deja la bandeja intacta; el cierre válido avisa una sola vez.
        $closeKey = (string) Str::uuid();
        $close = ['returned_quantity' => 15, 'return_production_unit_id' => $otherUnit->id];
        $this->command('POST', "/repartos/{$deliveryId}/cierre", [...$close, 'returned_quantity' => 14])->assertConflict();
        $this->assertDatabaseCount('app_notifications', 3);
        $this->command('POST', "/repartos/{$deliveryId}/cierre", $close, $closeKey)->assertOk();
        $this->command('POST', "/repartos/{$deliveryId}/cierre", $close, $closeKey)->assertOk();
        $surplus = AppNotification::query()->where('type', 'delivery_egg_surplus')->sole();
        $this->assertStringContainsString('15 huevos', $surplus->message);
        $this->assertStringContainsString($otherUnit->name, $surplus->message);
        $this->assertFalse($surplus->is_alert);
        $this->assertSame($supervisor->id, $surplus->recipient_id);
        $this->assertDatabaseCount('app_notifications', 4);
        $remainingNegative = AppNotification::query()->where('type', 'egg_stock_negative')->whereNull('resolved_at')->sole();
        $this->assertSame($negative->id, $remainingNegative->id);

        // Consulta: el supervisor ve ambas urgencias y el vínculo al módulo en su bandeja.
        Sanctum::actingAs($supervisor, ['api:access']);
        $this->getJson('/api/v1/notificaciones/'.$negative->public_id)->assertOk()
            ->assertJsonPath('data.urgencia', 'alto')
            ->assertJsonPath('data.entidad.id', (string) $unit->id)
            ->assertJsonPath('data.modulo', 'inventory');
        $this->getJson('/api/v1/notificaciones/'.$surplus->public_id)->assertOk()
            ->assertJsonPath('data.urgencia', 'bajo')
            ->assertJsonPath('data.modulo', 'deliveries')
            ->assertJsonPath('data.entidad.ruta', '/administracion/repartos/repartos');
    }

    // Flujo: el saldo cero y el cierre sin devolución no generan alertas.
    public function test_no_egg_alert_is_issued_for_exact_stock_and_no_surplus(): void
    {
        // Preparación: da al repartidor permisos de supervisión y carga una cuenta con diez huevos.
        $actor = $this->signIn([
            'can_start_deliveries', 'can_update_own_deliveries', 'can_monitor_deliveries', 'can_view_notifications',
        ]);
        $unit = ProductionUnit::factory()->create();
        app(RecordEggStockTransactionAction::class)->execute($unit, 'manual_receipt', 10, (string) Str::uuid(), $actor);

        // Requests: carga y entrega todos los huevos antes de cerrar sin devolución.
        $deliveryId = $this->command('POST', '/repartos', ['production_unit_id' => $unit->id, 'quantity' => 10])
            ->assertCreated()->json('data.id');
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001', 'status' => 'delivered',
            'items' => [['unit' => 'huevo', 'amount' => '10', 'eggs_per_unit' => 1]],
        ])->assertOk();
        $this->command('POST', "/repartos/{$deliveryId}/cierre", ['returned_quantity' => 0])->assertOk();
        $this->assertDatabaseCount('app_notifications', 0);
    }

    // Flujo: una entrega puede registrar la diferencia real, que exige ajustar el reparto antes del cierre.
    public function test_delivery_shortfall_stays_open_until_a_missing_load_is_recorded(): void
    {
        // Preparación: registra un maple sin dejar negativo el stock de la UP.
        $actor = $this->signIn([
            'can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries',
            'can_monitor_deliveries', 'can_view_notifications',
        ]);
        $unit = ProductionUnit::factory()->create();
        app(RecordEggStockTransactionAction::class)->execute($unit, 'manual_receipt', 45, (string) Str::uuid(), $actor);
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id,
            'items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]],
        ])->assertCreated()->json('data.id');

        // Request: acepta y contabiliza la entrega de un maple y medio y conserva el saldo con signo.
        $stopKey = (string) Str::uuid();
        $stop = [
            'client_reference' => '01K00000000000000000000001', 'status' => 'delivered',
            'items' => [['unit' => 'maple', 'amount' => '1.5', 'eggs_per_unit' => 30]],
        ];
        $this->command('POST', "/repartos/{$deliveryId}/entregas", $stop, $stopKey)->assertOk()
            ->assertJsonPath('data.delivered_quantity', 45)
            ->assertJsonPath('data.total_amount', '150.000');
        $this->command('POST', "/repartos/{$deliveryId}/entregas", $stop, $stopKey)->assertOk();
        $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.remaining_quantity', -15)
            ->assertJsonPath('data.unit_balances.rows.0.remaining_amount', '-0.5');

        // Request: el cierre negativo se rechaza y la alerta sigue disponible para supervisión.
        $this->command('POST', "/repartos/{$deliveryId}/cierre", ['returned_quantity' => 0])->assertConflict();
        $notice = AppNotification::query()->sole();
        $this->assertSame('delivery_egg_balance_negative', $notice->type);
        $this->assertSame('alto', $notice->urgency->value);
        $this->assertSame($deliveryId, $notice->entity_id);
        $this->getJson('/api/v1/alertas-operativas?up_id='.$unit->id)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.entidad.id', $deliveryId);

        // Request: registrar la carga física que faltaba salda la diferencia y habilita el cierre.
        $this->command('POST', "/repartos/{$deliveryId}/cargas", [
            'production_unit_id' => $unit->id, 'items' => [['unit' => 'maple', 'amount' => '0.5', 'eggs_per_unit' => 30]],
        ])->assertOk()->assertJsonPath('data.remaining_quantity', 0);
        $this->getJson('/api/v1/alertas-operativas/resumen?up_id='.$unit->id)->assertOk()->assertJsonPath('data.total', 0);
        $this->assertNotNull($notice->fresh()->resolved_at);
        $this->command('POST', "/repartos/{$deliveryId}/cierre", ['returned_quantity' => 0])->assertOk()->assertJsonPath('data.remaining_quantity', 0);
        $this->assertSame(0, app(GetEggStockBalanceQuery::class)->execute($unit)['balance']);
    }

    // Flujo: el sobrante exige destino explícito y se registra sólo cuando coincide con el saldo del reparto.
    public function test_close_requires_a_return_unit_and_rejects_more_eggs_than_remaining(): void
    {
        // Preparación: registra una carga inicial que deja el stock de la UP en cero.
        $actor = $this->signIn([
            'can_start_deliveries', 'can_update_own_deliveries', 'can_monitor_deliveries', 'can_view_notifications',
        ]);
        $unit = ProductionUnit::factory()->create();
        app(RecordEggStockTransactionAction::class)->execute($unit, 'manual_receipt', 10, (string) Str::uuid(), $actor);
        $deliveryId = $this->command('POST', '/repartos', ['production_unit_id' => $unit->id, 'quantity' => 10])
            ->assertCreated()->json('data.id');

        // Request: rechaza una devolución sin destino o por encima de la carga registrada.
        $this->command('POST', "/repartos/{$deliveryId}/cierre", ['returned_quantity' => 10])->assertUnprocessable()
            ->assertJsonValidationErrors('return_production_unit_id');
        $this->command('POST', "/repartos/{$deliveryId}/cierre", [
            'returned_items' => [['unit' => 'huevo', 'amount' => '12', 'eggs_per_unit' => 1]],
            'return_production_unit_id' => $unit->id,
        ])->assertConflict();
        $this->assertSame(0, app(GetEggStockBalanceQuery::class)->execute($unit)['balance']);

        // Request: el destino elegido recibe la cantidad exacta y el aviso queda como informativo.
        $this->command('POST', "/repartos/{$deliveryId}/cierre", ['returned_quantity' => 10, 'return_production_unit_id' => $unit->id])
            ->assertOk()->assertJsonPath('data.return_production_unit.id', $unit->id)->assertJsonPath('data.remaining_quantity', 0);
        $this->assertSame(10, app(GetEggStockBalanceQuery::class)->execute($unit)['balance']);
        $this->assertDatabaseCount('app_notifications', 1);
        $this->assertDatabaseHas('app_notifications', ['type' => 'delivery_egg_surplus', 'urgency' => 'bajo', 'is_alert' => false]);
    }

    // Verifica el PIN de inicio y cierre sin persistirlo en el comando del reparto.
    public function test_start_and_close_require_the_drivers_valid_pin_without_persisting_it(): void
    {
        // Preparación: declara la unidad y el vehículo que forman parte del comando.
        $actor = $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $start = ['production_unit_id' => $unit->id, 'quantity' => 10, 'vehicle_id' => Vehicle::factory()->create()->public_id];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];

        // Request: rechaza el PIN ausente o inválido sin iniciar un reparto.
        $this->postJson('/api/v1/repartos', $start, $headers)->assertUnprocessable();
        $this->command('POST', '/repartos', [...$start, 'pin' => '9999'])->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_PIN');
        $this->assertDatabaseCount('deliveries', 0);
        $this->assertSame(1, RateLimiter::attempts('operation-pin|'.$actor->id));

        // Request: inicia con PIN válido y verifica que el hash no lo incluya.
        $key = (string) Str::uuid();
        $deliveryId = $this->command('POST', '/repartos', $start, $key)->assertCreated()->json('data.id');
        $this->assertSame(0, RateLimiter::attempts('operation-pin|'.$actor->id));
        $this->assertDatabaseHas('deliveries', [
            'public_id' => $deliveryId,
            'start_request_hash' => hash('sha256', json_encode(['idempotency_key' => $key, ...$start])),
        ]);

        // Request: el cierre también exige PIN sin alterar el reparto ante un rechazo.
        $close = ['returned_quantity' => 10, 'return_production_unit_id' => $unit->id];
        $this->postJson("/api/v1/repartos/{$deliveryId}/cierre", $close, $headers)->assertUnprocessable();
        $this->command('POST', "/repartos/{$deliveryId}/cierre", [...$close, 'pin' => '9999'])
            ->assertUnauthorized()->assertJsonPath('code', 'INVALID_PIN');
        $this->assertDatabaseHas('deliveries', ['public_id' => $deliveryId, 'status' => 'active']);
        // Request: cierra con PIN válido y conserva el estado final esperado.
        $this->command('POST', "/repartos/{$deliveryId}/cierre", $close)->assertOk();
        $this->assertDatabaseHas('deliveries', ['public_id' => $deliveryId, 'status' => 'completed']);
    }

    public function test_delivery_pin_must_be_configured_and_is_locked_after_repeated_failures(): void
    {
        $actor = $this->signIn(['can_start_deliveries']);
        $actor->forceFill(['operation_pin_hash' => null])->save();
        $this->command('POST', '/repartos', ['quantity' => 10])->assertStatus(422)
            ->assertJsonPath('code', 'PIN_NOT_CONFIGURED');

        $actor->forceFill([

            'operation_pin_hash' => app(PinHasher::class)->hash('0007'),
        ])->save();
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->command('POST', '/repartos', ['quantity' => 10, 'pin' => '9999'])
                ->assertUnauthorized()->assertJsonPath('code', 'INVALID_PIN');
        }
        $this->command('POST', '/repartos', ['quantity' => 10, 'pin' => '9999'])
            ->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
        $this->command('POST', '/repartos', ['quantity' => 10])
            ->assertStatus(429)->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_delivery_role_can_start_without_preassigned_clients_and_replay_without_duplicate_load(): void
    {
        // Preparación: autentica un repartidor y crea una unidad productiva operativa.
        $actor = $this->signIn(['can_start_deliveries', 'can_view_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $key = (string) Str::uuid();
        $payload = ['production_unit_id' => $unit->id, 'quantity' => 120];

        // Request: inicia el reparto con una carga de huevos.
        $created = $this->command('POST', '/repartos', $payload, $key)->assertCreated();

        // Verificación: el repartidor decide a quién visitar; no se crean pendientes.
        $created->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.loaded_quantity', 120)
            ->assertJsonCount(0, 'data.stops');
        $deliveryId = $created->json('data.id');
        $this->assertDatabaseHas('deliveries', [
            'public_id' => $deliveryId,
            'driver_id' => $actor->id,
            'status' => 'active',
            'loaded_quantity' => 120,
        ]);
        $this->assertDatabaseCount('delivery_loads', 1);
        $this->assertDatabaseCount('delivery_stops', 0);
        $this->assertDatabaseHas('egg_stock_transactions', [
            'reference_type' => 'delivery',
            'reference_id' => $deliveryId,
            'type' => 'distribution_preparation',
            'quantity' => 120,
        ]);

        // Request: repite exactamente la misma operación offline al recuperar la conexión.
        $this->command('POST', '/repartos', $payload, $key)->assertCreated()->assertJsonPath('data.id', $deliveryId);

        // Verificación: la repetición idempotente no crea otra carga ni otra preparación de stock.
        $this->assertDatabaseCount('deliveries', 1);
        $this->assertDatabaseCount('delivery_loads', 1);
        $this->assertDatabaseCount('delivery_stops', 0);
        $this->assertDatabaseCount('egg_stock_transactions', 1);
    }

    // Verifica que el reparto exponga únicamente las cargas asociadas al uso de su vehículo.
    public function test_delivery_responses_include_fuel_entries_from_the_current_vehicle_usage(): void
    {
        // Preparación: autentica un repartidor con permiso para registrar combustible.
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries', 'can_record_delivery_fuel']);
        // Request: inicia un reparto y obtiene sus referencias de vehículo y uso.
        $created = $this->command('POST', '/repartos', ['quantity' => 60])->assertCreated();
        $deliveryId = $created->json('data.id');
        $vehicleId = $created->json('data.vehicle.id');
        $usageId = $created->json('data.vehicle_usage.id');
        $key = (string) Str::uuid();

        // Mutación: registra una carga de combustible vinculada al uso activo.
        $this->json('POST', "/api/v1/vehiculos/{$vehicleId}/combustible", [
            'usage_id' => $usageId,
            'liters' => '32.5',
            'fuel_type' => 'Nafta',
            'amount' => '1789.500',
            'occurred_at' => now()->toIso8601String(),
            'supplier' => 'Estación de prueba',
        ], ['Idempotency-Key' => $key])->assertCreated();

        // Consulta: comprueba que el detalle devuelve los datos monetarios y de litros.
        $this->getJson("/api/v1/repartos/{$deliveryId}")
            ->assertOk()
            ->assertJsonPath('data.vehicle_usage.fuel_entries.0.liters', '32.500')
            ->assertJsonPath('data.vehicle_usage.fuel_entries.0.amount', '1789.500')
            ->assertJsonPath('data.vehicle_usage.fuel_entries.0.supplier', 'Estación de prueba');

        // Consulta: comprueba que el listado usado por la app también incluye la carga.
        $this->getJson('/api/v1/repartos/actuales')
            ->assertOk()
            ->assertJsonPath('data.0.vehicle_usage.fuel_entries.0.fuel_type', 'Nafta');
    }

    public function test_driver_chooses_clients_in_any_order_and_can_add_an_idempotent_mid_route_load(): void
    {
        $actor = $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id, 'quantity' => 60,
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/repartos/clientes?limit=2')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', '01K00000000000000000000001');
        $this->getJson('/api/v1/repartos/clientes?search=&limit=50')->assertOk()
            ->assertJsonCount(6, 'data');
        $this->getJson('/api/v1/repartos/clientes?search=Estación')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', '01K00000000000000000000006');

        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000006', 'status' => 'delivered',
            'items' => [['unit' => 'huevo', 'amount' => '40', 'eggs_per_unit' => 1]],
        ])->assertOk()->assertJsonPath('data.client_reference', '01K00000000000000000000006');

        $key = (string) Str::uuid();
        $this->command('POST', "/repartos/{$deliveryId}/cargas", ['quantity' => 30], $key)
            ->assertOk()->assertJsonPath('data.loaded_quantity', 90)
            ->assertJsonPath('data.remaining_quantity', 50)
            ->assertJsonCount(2, 'data.loads');
        $this->command('POST', "/repartos/{$deliveryId}/cargas", ['quantity' => 30], $key)
            ->assertOk()->assertJsonPath('data.loaded_quantity', 90);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", ['quantity' => 31], $key)->assertStatus(409);

        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001', 'status' => 'delivered',
            'items' => [['unit' => 'huevo', 'amount' => '20', 'eggs_per_unit' => 1]],
        ])->assertOk();
        $this->assertDatabaseHas('delivery_stops', [
            'client_reference' => '01K00000000000000000000006', 'sequence' => 1, 'delivery_id' => Delivery::query()->where('public_id', $deliveryId)->firstOrFail()->id,
        ]);
        $this->assertDatabaseHas('delivery_stops', [
            'client_reference' => '01K00000000000000000000001', 'sequence' => 2,
        ]);
        $this->assertDatabaseHas('delivery_loads', [
            'delivery_id' => Delivery::query()->where('public_id', $deliveryId)->firstOrFail()->id,
            'quantity' => 30, 'type' => 'additional', 'created_by' => $actor->id,
        ]);
        $this->assertDatabaseCount('delivery_loads', 2);
        $this->assertDatabaseHas('egg_stock_transactions', [
            'reference_id' => $deliveryId, 'type' => 'distribution_preparation',
            'quantity' => 30,
        ]);
        $this->assertDatabaseCount('egg_stock_transactions', 2);
        $this->assertDatabaseCount('delivery_stops', 2);

        $this->command('POST', "/repartos/{$deliveryId}/cierre", ['returned_quantity' => 30, 'return_production_unit_id' => $unit->id])
            ->assertOk()
            ->assertJsonPath('data.loaded_quantity', 90)
            ->assertJsonPath('data.delivered_quantity', 60)
            ->assertJsonPath('data.returned_quantity', 30);
        $this->assertDatabaseHas('egg_stock_transactions', [
            'reference_id' => $deliveryId, 'type' => 'distribution_return', 'quantity' => 30,
        ]);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", ['quantity' => 30], $key)
            ->assertOk()->assertJsonPath('data.loaded_quantity', 90);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", ['quantity' => 1])->assertStatus(409);
    }

    public function test_unknown_client_and_foreign_driver_cannot_modify_a_delivery(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id, 'quantity' => 10,
        ])->assertCreated()->json('data.id');

        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => 'unknown', 'status' => 'delivered',
            'items' => [['unit' => 'huevo', 'amount' => '1', 'eggs_per_unit' => 1]],
        ])->assertStatus(409);
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001', 'status' => 'pending',
        ])->assertUnprocessable();

        $other = User::factory()->create();
        $other->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_update_own_deliveries', 'web'));
        Sanctum::actingAs($other, ['api:access']);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", ['quantity' => 10])->assertForbidden();
        $this->assertDatabaseCount('delivery_stops', 0);
        $this->assertDatabaseCount('delivery_loads', 1);
    }

    public function test_visit_without_delivery_records_zero_eggs_without_items(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id, 'quantity' => 10,
        ])->assertCreated()->json('data.id');

        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001', 'status' => 'not_delivered',
            'visit_reason' => 'Negocio cerrado',
        ])->assertOk()
            ->assertJsonPath('data.delivered_quantity', 0)
            ->assertJsonPath('data.items', []);
        $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.remaining_quantity', 10)
            ->assertJsonPath('data.unit_balances.rows.0.remaining_amount', '10');
    }

    public function test_mixed_and_fractional_loads_keep_their_conversion_snapshot(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $this->getJson('/api/v1/repartos/unidades')->assertOk()
            ->assertJsonPath('data.1.id', 'maple')
            ->assertJsonPath('data.1.eggs_per_unit', 30);

        $initial = ['production_unit_id' => $unit->id, 'items' => [
            ['unit' => 'maple', 'amount' => '0.5', 'eggs_per_unit' => 30],
            ['unit' => 'huevo', 'amount' => '5', 'eggs_per_unit' => 1],
        ]];
        $started = $this->command('POST', '/repartos', $initial)->assertCreated()
            ->assertJsonPath('data.loaded_quantity', 20)
            ->assertJsonPath('data.loads.0.items.0.eggs', 15)
            ->assertJsonPath('data.loads.0.items.1.eggs', 5);
        $deliveryId = $started->json('data.id');

        $additional = ['items' => [
            ['unit' => 'cajon_6', 'amount' => '1', 'eggs_per_unit' => 180],
            ['unit' => 'maple', 'amount' => '0.5', 'eggs_per_unit' => 30],
        ]];
        $key = (string) Str::uuid();
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $additional, $key)->assertOk()
            ->assertJsonPath('data.loaded_quantity', 215)
            ->assertJsonPath('data.loads.1.quantity', 195)
            ->assertJsonPath('data.loads.1.items.1.eggs', 15);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $additional, $key)->assertOk()
            ->assertJsonPath('data.loaded_quantity', 215);
        $changed = $additional;
        $changed['items'][0]['amount'] = '0.5';
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $changed, $key)->assertStatus(409);

        $this->command('POST', "/repartos/{$deliveryId}/cargas", [
            'items' => [['unit' => 'maple', 'amount' => '0.1', 'eggs_per_unit' => 30]],
        ])->assertOk()->assertJsonPath('data.loaded_quantity', 218);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", [
            'items' => [['unit' => 'huevo', 'amount' => '0.5', 'eggs_per_unit' => 1]],
        ])->assertUnprocessable();
        $this->command('POST', "/repartos/{$deliveryId}/cargas", [
            'items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 29]],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('delivery_loads', 3);
        $this->assertDatabaseHas('egg_stock_transactions', [
            'reference_id' => $deliveryId, 'quantity' => 195, 'type' => 'distribution_preparation',
        ]);

        // Las cargas previas no se recalculan si el catálogo cambia más adelante.
        // Simula una definición histórica importada distinta para comprobar la copia de la carga.
        EggPresentation::query()->where('code', 'maple')->update(['eggs_per_unit' => 24]);
        $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.loads.0.items.0.eggs_per_unit', 30)
            ->assertJsonPath('data.loads.0.items.0.eggs', 15);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $additional, $key)->assertOk()
            ->assertJsonPath('data.loaded_quantity', 218);
        $this->command('POST', "/repartos/{$deliveryId}/cargas", [
            'items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]],
        ])->assertUnprocessable();
    }

    public function test_loads_created_before_the_items_migration_still_read_as_eggs(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id, 'quantity' => 12,
        ])->assertCreated()->json('data.id');
        Delivery::query()->where('public_id', $deliveryId)->firstOrFail()
            ->loads()->firstOrFail()->forceFill(['items' => null, 'request_hash' => null])->save();

        $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.loads.0.quantity', 12)
            ->assertJsonPath('data.loads.0.items.0.unit', 'huevo')
            ->assertJsonPath('data.loads.0.items.0.eggs', 12);
    }

    // Flujo: verifica el saldo de cada presentación después de las entregas, la recarga y el reintento.
    public function test_delivery_items_decrement_only_their_real_loaded_presentation_and_replay_safely(): void
    {
        // Preparación: inicia un reparto con huevos sueltos y maples.
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $started = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id,
            'items' => [
                ['unit' => 'huevo', 'amount' => '5', 'eggs_per_unit' => 1],
                ['unit' => 'maple', 'amount' => '2', 'eggs_per_unit' => 30],
            ],
        ])->assertCreated();
        $deliveryId = $started->json('data.id');
        $rows = array_column($started->json('data.unit_balances.rows'), null, 'unit');
        $this->assertSame('5', $rows['huevo']['loaded_amount']);
        $this->assertSame('2', $rows['maple']['loaded_amount']);

        $key = (string) Str::uuid();
        $first = ['client_reference' => '01K00000000000000000000001', 'status' => 'delivered', 'items' => [
            ['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30],
            ['unit' => 'huevo', 'amount' => '3', 'eggs_per_unit' => 1],
        ]];
        // Request: registra ambas presentaciones y comprueba la equivalencia del maple.
        $this->command('POST', "/repartos/{$deliveryId}/entregas", $first, $key)->assertOk()
            ->assertJsonPath('data.delivered_quantity', 33)
            ->assertJsonPath('data.items.0.eggs', 30);
        // Request: exige el desglose por presentación y comprueba que el reintento no duplica la entrega.
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000002', 'status' => 'delivered', 'delivered_quantity' => 1,
        ])->assertUnprocessable();
        $this->command('POST', "/repartos/{$deliveryId}/entregas", $first, $key)->assertOk();
        $this->assertDatabaseCount('delivery_stops', 1);
        // Consulta: verifica los saldos por presentación sin depender de la posición de sus filas.
        $detail = $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.delivered_quantity', 33)
            ->assertJsonPath('data.remaining_quantity', 32);
        $rows = array_column($detail->json('data.unit_balances.rows'), null, 'unit');
        $this->assertSame('3', $rows['huevo']['delivered_amount']);
        $this->assertSame('2', $rows['huevo']['remaining_amount']);
        $this->assertSame('1', $rows['maple']['delivered_amount']);
        $this->assertSame('1', $rows['maple']['remaining_amount']);

        // Request: rechaza la equivalencia incorrecta y registra la recarga de maples.
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000002', 'status' => 'delivered',
            'items' => [['unit' => 'maple', 'amount' => '2', 'eggs_per_unit' => 29]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.unit');
        $reloaded = $this->command('POST', "/repartos/{$deliveryId}/cargas", [
            'items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]],
        ])->assertOk();
        $rows = array_column($reloaded->json('data.unit_balances.rows'), null, 'unit');
        $this->assertSame('2', $rows['maple']['remaining_amount']);

        // Request y consulta: entrega los maples restantes y comprueba que los huevos sueltos quedan en el reparto.
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000002', 'status' => 'delivered',
            'items' => [['unit' => 'maple', 'amount' => '2', 'eggs_per_unit' => 30]],
        ])->assertOk()->assertJsonPath('data.delivered_quantity', 60);
        $detail = $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk();
        $rows = array_column($detail->json('data.unit_balances.rows'), null, 'unit');
        $this->assertSame('0', $rows['maple']['remaining_amount']);
        $this->assertSame('2', $rows['huevo']['remaining_amount']);
    }

    public function test_fractional_delivery_uses_the_load_conversion_snapshot(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id,
            'items' => [['unit' => 'maple', 'amount' => '0.5', 'eggs_per_unit' => 30]],
        ])->assertCreated()->json('data.id');

        // Simula una definición histórica importada distinta para comprobar la copia de la carga.
        EggPresentation::query()->where('code', 'maple')->update(['eggs_per_unit' => 24]);
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001', 'status' => 'delivered',
            'items' => [['unit' => 'maple', 'amount' => '0.5', 'eggs_per_unit' => 30, 'unit_price' => 100]],
        ])->assertOk()->assertJsonPath('data.delivered_quantity', 15);
        $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.unit_balances.rows.0.remaining_amount', '0');

    }

    public function test_driver_can_record_location_and_delivery_then_close_and_return_stock(): void
    {
        // Preparación: inicia un reparto activo con permisos operativos.
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries', 'can_publish_delivery_location']);
        $unit = ProductionUnit::factory()->create();
        $start = $this->command('POST', '/repartos', ['production_unit_id' => $unit->id, 'quantity' => 120]);
        $start->assertCreated();
        $deliveryId = $start->json('data.id');

        // Request: sincroniza una muestra GPS y repite el mismo lote.
        $location = [[
            'client_event_id' => (string) Str::uuid(),
            'latitude' => -34.73,
            'longitude' => -56.218,
            'accuracy' => 8.5,
            'speed' => 4.2,
            'captured_at' => '2026-09-29T16:00:00-03:00',
        ]];
        $this->postJson("/api/v1/repartos/{$deliveryId}/ubicaciones/lote", ['locations' => $location])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);
        $this->postJson("/api/v1/repartos/{$deliveryId}/ubicaciones/lote", ['locations' => $location])
            ->assertOk()
            ->assertJsonPath('data.duplicates', 1);

        // Request: registra la entrega de un cliente y cierra con huevos devueltos.
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001',
            'status' => 'delivered',
            'items' => [['unit' => 'huevo', 'amount' => '40', 'eggs_per_unit' => 1]],
        ])->assertOk();
        $closed = $this->command('POST', "/repartos/{$deliveryId}/cierre", [
            'returned_quantity' => 80,
            'return_production_unit_id' => $unit->id,
            'notes' => 'Cierre de prueba',
        ])->assertOk();

        // Verificación: el reparto queda cerrado y la devolución vuelve al stock técnico.
        $closed->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.delivered_quantity', 40)
            ->assertJsonPath('data.returned_quantity', 80);
        $this->assertDatabaseHas('deliveries', ['public_id' => $deliveryId, 'status' => 'completed', 'returned_quantity' => 80]);
        $this->assertDatabaseCount('delivery_location_points', 1);
        $this->assertDatabaseHas('egg_stock_transactions', [
            'reference_type' => 'delivery',
            'reference_id' => $deliveryId,
            'type' => 'distribution_return',
            'quantity' => 80,
        ]);
    }

    public function test_driver_can_query_only_their_active_delivery(): void
    {
        // Preparación: registra repartos activos de dos usuarios en unidades diferentes.
        $firstDriver = $this->signIn(['can_start_deliveries', 'can_view_own_deliveries']);
        $firstUnit = ProductionUnit::factory()->create([
            'latitude' => '-34.901100',
            'longitude' => '-56.164500',
        ]);
        $secondUnit = ProductionUnit::factory()->create([
            'latitude' => '-33.413100',
            'longitude' => '-56.500000',
        ]);
        $firstDelivery = $this->command('POST', '/repartos', [
            'production_unit_id' => $firstUnit->id,
            'quantity' => 10,
        ])->assertCreated();

        $secondDriver = User::factory()->create([
            'operation_pin_hash' => app(PinHasher::class)->hash('0007'),

            'pin_pepper_version' => config('identity.pin.pepper_version'),
            'pin_daily_window_started_at' => now(),
        ]);
        $secondDriver->roles()->firstOrFail()->givePermissionTo([
            Permission::findOrCreate('can_start_deliveries', 'web'),
            Permission::findOrCreate('can_view_own_deliveries', 'web'),
        ]);
        Sanctum::actingAs($secondDriver, ['api:access']);
        $secondDelivery = $this->command('POST', '/repartos', [
            'production_unit_id' => $secondUnit->id,
            'quantity' => 10,
        ])->assertCreated();

        // Acción: filtra el reparto activo del segundo operador y consulta sus coordenadas de unidad.
        $secondResponse = $this->getJson("/api/v1/repartos/actuales?production_unit_id={$secondUnit->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.production_unit.latitude', '-33.413100')
            ->assertJsonPath('data.0.production_unit.longitude', '-56.500000');
        $this->assertSame($secondDelivery->json('data.id'), $secondResponse->json('data.0.id'));

        // Acción: filtra la unidad propia y confirma que otro repartidor no amplía el resultado.
        Sanctum::actingAs($firstDriver, ['api:access']);
        $firstResponse = $this->getJson("/api/v1/repartos/actuales?production_unit_id={$firstUnit->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame($firstDelivery->json('data.id'), $firstResponse->json('data.0.id'));
        $this->getJson("/api/v1/repartos/actuales?production_unit_id={$secondUnit->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // Flujo: filtra históricos y actuales por unidad y expone sus coordenadas persistidas.
    public function test_monitor_can_filter_current_and_history_by_unit_and_read_unit_coordinates(): void
    {
        // Preparación: crea repartos reales asociados a dos unidades con puntos conocidos.
        $firstUnit = ProductionUnit::factory()->create([
            'latitude' => '-34.901100',
            'longitude' => '-56.164500',
        ]);
        $secondUnit = ProductionUnit::factory()->create([
            'latitude' => '-33.413100',
            'longitude' => '-56.500000',
        ]);
        $firstDelivery = Delivery::factory()->create(['production_unit_id' => $firstUnit->id]);
        Delivery::factory()->create(['production_unit_id' => $secondUnit->id]);
        $this->signIn(['can_monitor_deliveries', 'can_view_delivery_history']);

        // Acción: obtiene repartos históricos filtrados y comprueba la ubicación de su unidad.
        $this->getJson("/api/v1/repartos?production_unit_id={$firstUnit->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $firstDelivery->public_id)
            ->assertJsonPath('data.0.production_unit.latitude', '-34.901100')
            ->assertJsonPath('data.0.production_unit.longitude', '-56.164500');

        // Acción: filtra repartos actuales y consulta el detalle con el mismo contrato de ubicación.
        $current = $this->getJson("/api/v1/repartos/actuales?production_unit_id={$secondUnit->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.production_unit.id', $secondUnit->id)
            ->assertJsonPath('data.0.production_unit.latitude', '-33.413100');
        $this->getJson('/api/v1/repartos/'.$current->json('data.0.id'))
            ->assertOk()
            ->assertJsonPath('data.production_unit.longitude', '-56.500000');

        // Verificación: rechaza identificadores de unidad que no existen.
        $this->getJson('/api/v1/repartos?production_unit_id=999999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['production_unit_id']);
    }

    public function test_user_without_delivery_permission_is_forbidden_from_starting_a_delivery(): void
    {
        // Preparación: autentica un usuario que sólo posee un permiso de lectura no relacionado.
        $this->signIn(['can_login_native']);

        // Request: intenta iniciar un reparto sin permiso de operación.
        $response = $this->command('POST', '/repartos', ['quantity' => 10]);

        // Verificación: la autorización ocurre antes de cualquier escritura.
        $response->assertForbidden();
        $this->getJson('/api/v1/repartos/clientes')->assertForbidden();
        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_driver_cannot_read_another_drivers_delivery_without_monitor_permission(): void
    {
        // Preparación: crea un reparto con un primer repartidor.
        $firstDriver = $this->signIn(['can_start_deliveries', 'can_view_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $created = $this->command('POST', '/repartos', ['production_unit_id' => $unit->id, 'quantity' => 10])->assertCreated();
        $deliveryId = $created->json('data.id');

        // Preparación: cambia la sesión a otro repartidor sin permiso de monitoreo.
        $secondDriver = User::factory()->create();
        $secondDriver->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_view_own_deliveries', 'web'));
        Sanctum::actingAs($secondDriver, ['api:access']);

        // Request: intenta consultar el reparto ajeno.
        $response = $this->getJson("/api/v1/repartos/{$deliveryId}");

        // Verificación: no se revela la información de otro repartidor.
        $response->assertForbidden();
        $this->assertNotSame($firstDriver->id, $secondDriver->id);
        $this->assertInstanceOf(Delivery::class, Delivery::query()->where('public_id', $deliveryId)->first());
    }

    // Flujo: cada carga descuenta su UP; la descarga final concentra sobrantes en el destino elegido.
    public function test_multiple_load_origins_and_itemized_return_move_stock_once(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $firstUnit = ProductionUnit::factory()->create();
        $secondUnit = ProductionUnit::factory()->create();
        $query = app(GetEggStockBalanceQuery::class);
        // Consulta: conserva los saldos iniciales de las dos cuentas.
        $firstBalance = $query->execute($firstUnit)['balance'];
        $secondBalance = $query->execute($secondUnit)['balance'];
        // Requests: inicia y recarga desde UP distintas.
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $firstUnit->id, 'items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]],
        ])->assertCreated()->assertJsonPath('data.loads.0.production_unit.id', $firstUnit->id)->json('data.id');
        $loadKey = (string) Str::uuid();
        $load = ['production_unit_id' => $secondUnit->id, 'items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]]];
        $loaded = $this->command('POST', "/repartos/{$deliveryId}/cargas", $load, $loadKey)->assertOk();
        $this->assertEqualsCanonicalizing([$firstUnit->id, $secondUnit->id], array_column(array_column($loaded->json('data.loads'), 'production_unit'), 'id'));
        $this->command('POST', "/repartos/{$deliveryId}/cargas", $load, $loadKey)->assertOk();
        $this->assertSame($firstBalance - 30, $query->execute($firstUnit)['balance']);
        $this->assertSame($secondBalance - 30, $query->execute($secondUnit)['balance']);
        // Request: entrega medio maple con precio particular; no vuelve a descontar stock central.
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000001', 'status' => 'delivered',
            'items' => [['unit' => 'maple', 'amount' => '0.5', 'eggs_per_unit' => 30, 'unit_price' => 80]],
        ])->assertOk()->assertJsonPath('data.total_amount', '40.000');
        $this->assertSame($secondBalance - 30, $query->execute($secondUnit)['balance']);
        // Request: exige elegir destino cuando participaron varias UP.
        $return = ['returned_items' => [['unit' => 'maple', 'amount' => '1.5', 'eggs_per_unit' => 30]]];
        $this->command('POST', "/repartos/{$deliveryId}/cierre", $return)->assertUnprocessable()
            ->assertJsonValidationErrors('return_production_unit_id');
        // Request: devuelve todos los sobrantes a la segunda UP y repite la operación.
        $return['return_production_unit_id'] = $secondUnit->id;
        // Request: una descarga parcial no cierra el reparto ni acredita stock.
        $this->command('POST', "/repartos/{$deliveryId}/cierre", [
            'return_production_unit_id' => $secondUnit->id,
            'returned_items' => [['unit' => 'maple', 'amount' => '1', 'eggs_per_unit' => 30]],
        ])->assertConflict()->assertJsonPath('message', 'La descarga final debe incluir todos los huevos sobrantes para cerrar el reparto.');
        $this->assertDatabaseHas('deliveries', ['public_id' => $deliveryId, 'status' => 'active']);
        $this->assertSame($secondBalance - 30, $query->execute($secondUnit)['balance']);
        $closeKey = (string) Str::uuid();
        $this->command('POST', "/repartos/{$deliveryId}/cierre", $return, $closeKey)->assertOk()
            ->assertJsonPath('data.returned_quantity', 45)->assertJsonPath('data.returned_items.0.amount', '1.5')
            ->assertJsonPath('data.return_production_unit.id', $secondUnit->id);
        $this->command('POST', "/repartos/{$deliveryId}/cierre", $return, $closeKey)->assertOk();
        $this->assertSame($firstBalance - 30, $query->execute($firstUnit)['balance']);
        $this->assertSame($secondBalance + 15, $query->execute($secondUnit)['balance']);
        $this->assertDatabaseCount('delivery_loads', 2);
        $this->assertDatabaseCount('egg_stock_transactions', 3);
    }

    // Flujo: conserva milésimos exactos, admite precio personalizado entero y protege el historial.
    public function test_integer_unit_price_and_fractional_quantity_preserve_exact_total(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $unit = ProductionUnit::factory()->create();
        $presentation = EggPresentation::factory()->create(['eggs_per_unit' => 360, 'default_unit_price' => 200]);
        // Request: registra la carga con una presentación creada por administración.
        $deliveryId = $this->command('POST', '/repartos', [
            'production_unit_id' => $unit->id,
            'items' => [['unit' => $presentation->code, 'amount' => '1', 'eggs_per_unit' => 360]],
        ])->assertCreated()->json('data.id');
        $item = ['unit' => $presentation->code, 'amount' => '0.125', 'eggs_per_unit' => 360, 'unit_price' => 101];
        // Request: conserva exactamente $12,625, sin modificar el precio predeterminado.
        $event = (string) Str::uuid();
        $stop = ['client_reference' => '01K00000000000000000000001', 'status' => 'delivered', 'items' => [$item]];
        $this->command('POST', "/repartos/{$deliveryId}/entregas", $stop, $event)->assertOk()
            ->assertJsonPath('data.delivered_quantity', 45)->assertJsonPath('data.total_amount', '12.625')
            ->assertJsonPath('data.items.0.unit_price', 101)->assertJsonPath('data.items.0.line_amount', '12.625');
        $this->command('POST', "/repartos/{$deliveryId}/entregas", $stop, $event)->assertOk();
        $this->assertSame(200, $presentation->fresh()->default_unit_price);
        // Request: rechaza un precio fraccionario aun con una cantidad válida.
        $item['unit_price'] = 100.01;
        $this->command('POST', "/repartos/{$deliveryId}/entregas", [
            'client_reference' => '01K00000000000000000000002', 'status' => 'delivered', 'items' => [$item],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.unit_price');
        // Request: devuelve la fracción restante y conserva su presentación.
        $this->command('POST', "/repartos/{$deliveryId}/cierre", [
            'returned_items' => [['unit' => $presentation->code, 'amount' => '0.875', 'eggs_per_unit' => 360]],
            'return_production_unit_id' => $unit->id,
        ])->assertOk()->assertJsonPath('data.returned_quantity', 315);
        // Mutación de fixture: posteriores definiciones no reescriben el detalle guardado.
        $presentation->update(['name' => 'Nombre posterior', 'eggs_per_unit' => 24, 'default_unit_price' => 300]);
        $this->getJson("/api/v1/repartos/{$deliveryId}")->assertOk()
            ->assertJsonPath('data.delivered_amount', '12.625')
            ->assertJsonPath('data.stops.0.items.0.eggs_per_unit', 360)
            ->assertJsonPath('data.returned_items.0.eggs_per_unit', 360)
            ->assertJsonPath('data.unit_balances.rows.0.remaining_amount', '0');
    }

    // Flujo: el contrato exige origen explícito y permite consultar todas las UP operativas.
    public function test_new_load_commands_require_an_explicit_operating_unit(): void
    {
        $this->signIn(['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries']);
        $first = ProductionUnit::factory()->create();
        $second = ProductionUnit::factory()->create();
        // Request: no selecciona automáticamente la primera UP ni siquiera en desarrollo.
        $this->postJson('/api/v1/repartos', ['pin' => '0007', 'quantity' => 1, 'vehicle_id' => Vehicle::factory()->create()->public_id], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('production_unit_id');
        $this->getJson('/api/v1/repartos/unidades-productivas')->assertOk()->assertJsonCount(2, 'data');
        $deliveryId = $this->command('POST', '/repartos', ['production_unit_id' => $first->id, 'quantity' => 1])
            ->assertCreated()->json('data.id');
        // Request: la recarga también requiere origen, independientemente del de inicio.
        $this->postJson("/api/v1/repartos/{$deliveryId}/cargas", ['quantity' => 1], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('production_unit_id');
        $this->assertNotSame($first->id, $second->id);
    }
}
