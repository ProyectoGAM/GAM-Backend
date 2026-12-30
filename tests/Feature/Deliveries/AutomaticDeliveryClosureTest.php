<?php

namespace Tests\Feature\Deliveries;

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
use App\Services\IdentityAndAccess\PinHasher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AutomaticDeliveryClosureTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Verifica el corte local, la recuperación y una sola alerta por reparto. */
    public function test_scheduler_targets_prior_local_days_even_after_a_missed_run(): void
    {
        // Prepara repartos anteriores, uno al límite y uno ya cerrado.
        $older = Delivery::factory()->create(['started_at' => '2026-12-25T13:00:00-03:00']);
        $yesterday = Delivery::factory()->create(['started_at' => '2026-12-27T23:59:59-03:00']);
        $today = Delivery::factory()->create(['started_at' => '2026-12-28T00:00:00-03:00']);
        Delivery::factory()->completed()->create(['started_at' => '2026-12-27T13:00:00-03:00']);
        $dispatch = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'repartos:cerrar-vencidos'));

        // Comprueba el primer despacho y simula que el proceso vuelve cinco minutos después.
        $this->travelTo(CarbonImmutable::parse('2026-12-28T02:59:00Z'));
        $this->assertFalse($dispatch->isDue($this->app));
        $this->travelTo(CarbonImmutable::parse('2026-12-28T03:00:00Z'));
        $this->assertTrue($dispatch->isDue($this->app));
        $this->assertTrue($dispatch->onOneServer);
        $this->assertTrue($dispatch->runInBackground);
        $this->travelTo(CarbonImmutable::parse('2026-12-28T03:05:00Z'));
        $this->artisan('repartos:cerrar-vencidos')->assertSuccessful();
        $this->artisan('repartos:cerrar-vencidos')->assertSuccessful();

        // Consulta el estado persistido, el corte recuperado y la auditoría de sistema.
        $this->assertSame('2026-12-26T00:00:00-03:00', $older->fresh()->automatic_close['corte_en']);
        $this->assertSame('2026-12-28T00:00:00-03:00', $yesterday->fresh()->automatic_close['corte_en']);
        $this->assertSame('active', $today->refresh()->status->value);
        $this->assertDatabaseCount('operational_alerts', 2);
        $this->assertDatabaseCount('egg_stock_transactions', 0);
        $this->assertDatabaseHas('activity_log', ['event' => 'delivery_automatically_closed', 'subject_id' => $older->id, 'causer_id' => null]);
    }

    /** Confirma una devolución parcial con su diferencia y conserva el cargo y sus precios. */
    public function test_admin_confirms_only_physical_eggs_through_the_existing_delivery(): void
    {
        // Prepara un reparto con precio específico y una cuenta de cliente.
        $this->travelTo(CarbonImmutable::parse('2026-12-27T23:50:00-03:00'));
        $driver = $this->signInDriver();
        $unit = ProductionUnit::factory()->create();
        $otherUnit = ProductionUnit::factory()->create();
        $customer = Customer::factory()->withAccount()->create();
        $presentation = EggPresentation::query()->where('code', 'maple')->firstOrFail();
        $type = EggType::factory()->create();
        $color = EggColor::factory()->create();
        $presentation->prices()->create(['egg_type_id' => $type->id, 'egg_color_id' => $color->id, 'unit_price' => 330]);
        $item = ['unit' => 'maple', 'eggs_per_unit' => 30, 'egg_type_id' => $type->id, 'egg_color_id' => $color->id];
        $start = $this->start($unit, [[...$item, 'amount' => '2']]);
        $id = $start->json('data.id');
        $line = $start->json('data.loads.0.items.0.load_line_id');
        $path = '/api/v1/repartos/'.$id;
        $saleKey = (string) Str::uuid();
        $sale = [
            'client_reference' => $customer->public_id, 'status' => 'delivered', 'items' => [[...$item, 'amount' => '1']],
            'accounting_version' => 2, 'client_event_id' => $saleKey, 'payment' => ['amount' => '0.000'],
        ];

        // Vende antes del corte y configura el administrador que recibirá la alerta.
        $this->postJson($path.'/entregas', $sale, ['Idempotency-Key' => $saleKey])->assertOk();
        $admin = $this->signInAdmin();
        $pricePath = '/api/v1/inventario/presentaciones-huevos/maple/precios/'.$type->id.'/'.$color->id;
        $this->putJson($pricePath, ['unit_price' => 440])->assertConflict();

        // Ejecuta el cierre real en la cola síncrona de pruebas.
        $this->travelTo(CarbonImmutable::parse('2026-12-28T00:00:00-03:00'));
        $this->artisan('repartos:cerrar-vencidos')->assertSuccessful();
        $this->artisan('repartos:cerrar-vencidos')->assertSuccessful();
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.cierre_automatico.saldo_teorico', 30)
            ->assertJsonPath('data.conciliacion_pendiente', true)
            ->assertJsonPath('data.returned_quantity', 0)
            ->assertJsonPath('data.closed_financial_summary.merchandise_amount', '330.000')
            ->assertJsonPath('data.vehicle_usage.end_odometer_km', null);
        $this->assertDatabaseHas('vehicle_usages', ['active_vehicle_key' => null, 'end_odometer_km' => null]);
        $this->assertDatabaseCount('egg_stock_transactions', 1);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseCount('app_notifications', 1);
        $this->getJson('/api/v1/alertas-operativas?urgencia=medio')->assertOk()
            ->assertJsonPath('data.0.entidad.id', $id)->assertJsonPath('data.0.urgencia', 'medio');
        $this->putJson($pricePath, ['unit_price' => 440])->assertOk();

        // Un repartidor no puede conciliar. Un reintento de su venta ya aceptada sigue siendo válido.
        Sanctum::actingAs($driver, ['api:access']);
        $this->postJson($path.'/conciliacion', ['returned_quantity' => 0], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
        $this->postJson($path.'/entregas', $sale, ['Idempotency-Key' => $saleKey])->assertOk();
        $newKey = (string) Str::uuid();
        $this->postJson($path.'/entregas', [...$sale, 'client_event_id' => $newKey], ['Idempotency-Key' => $newKey])->assertConflict();
        $this->getJson('/api/v1/repartos/actuales')->assertOk()->assertJsonCount(0, 'data');

        // Un usuario con acceso al historial y a notificaciones sigue sin poder conciliar ni ver la alerta administrativa.
        $monitor = User::factory()->create();
        $monitor->roles()->firstOrFail()->givePermissionTo(array_map(
            fn (string $permission) => Permission::findOrCreate($permission, 'web'),
            ['can_view_delivery_history', 'can_view_notifications'],
        ));
        Sanctum::actingAs($monitor, ['api:access']);
        $this->getJson($path)->assertOk();
        $this->getJson('/api/v1/alertas-operativas?urgencia=medio')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($path.'/conciliacion', ['returned_quantity' => 0], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();

        // Prueba cantidades, justificación y origen, y confirma una sola devolución de 15 huevos.
        Sanctum::actingAs($admin, ['api:access']);
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $returned = ['returned_items' => [[...$item, 'amount' => '0.5', 'load_line_id' => $line]], 'return_production_unit_id' => $unit->id];
        $this->postJson($path.'/conciliacion', $returned, $headers)->assertUnprocessable()->assertJsonValidationErrors('motivo_diferencia');
        $returned['motivo_diferencia'] = 'Quince huevos rotos durante el reparto.';
        $this->postJson($path.'/conciliacion', [...$returned, 'return_production_unit_id' => $otherUnit->id], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('return_production_unit_id');
        $this->postJson($path.'/conciliacion', $returned, $headers)->assertOk()
            ->assertJsonPath('data.conciliacion_pendiente', false)
            ->assertJsonPath('data.conciliacion.diferencia', 15)
            ->assertJsonPath('data.returned_quantity', 15)
            ->assertJsonPath('data.returned_items.0.unit_price', 330)
            ->assertJsonPath('data.closed_financial_summary.merchandise_amount', '330.000')
            ->assertJsonMissingPath('data.conciliacion.request_hash');
        $this->postJson($path.'/conciliacion', $returned, $headers)->assertOk();
        $this->postJson($path.'/conciliacion', [...$returned, 'motivo_diferencia' => 'Otros datos'], $headers)->assertConflict();

        // Consulta el movimiento físico, el cargo original y la alerta resuelta.
        $this->assertDatabaseCount('egg_stock_transactions', 2);
        $this->assertDatabaseHas('egg_stock_transactions', ['type' => 'distribution_return', 'reference_id' => $id, 'quantity' => 15, 'production_unit_id' => $unit->id]);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseHas('activity_log', ['event' => 'delivery_reconciled', 'causer_id' => $admin->id]);
        $this->getJson('/api/v1/alertas-operativas?urgencia=medio')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNotNull(AppNotification::query()->where('entity_id', $id)->firstOrFail()->resolved_at);
    }

    /** Verifica qué ocurre con cero sobrantes y una visita pendiente. */
    public function test_zero_balance_still_requires_review_and_does_not_complete_pending_visits(): void
    {
        // Prepara una ruta vacía con una visita pendiente.
        $this->travelTo(CarbonImmutable::parse('2026-12-27T23:50:00-03:00'));
        $delivery = Delivery::factory()->create(['loaded_quantity' => 0]);
        $delivery->stops()->create([
            'client_reference' => (string) Str::ulid(), 'client_name' => 'Comercio', 'address' => 'Calle 123',
            'latitude' => -34.9, 'longitude' => -56.2, 'sequence' => 1, 'status' => 'pending',
        ]);
        $this->signInAdmin();
        $path = '/api/v1/repartos/'.$delivery->public_id;

        // Cierra la ruta y confirma el recuento en cero desde su detalle.
        $this->travelTo(CarbonImmutable::parse('2026-12-28T00:00:00-03:00'));
        $this->artisan('repartos:cerrar-vencidos')->assertSuccessful();
        $this->getJson($path)->assertOk()->assertJsonPath('data.cierre_automatico.visitas_pendientes', 1)
            ->assertJsonPath('data.cierre_automatico.saldo_teorico', 0)
            ->assertJsonPath('data.stops_summary.pending', 1)
            ->assertJsonPath('data.conciliacion_pendiente', true);
        $this->postJson($path.'/conciliacion', ['returned_quantity' => 0], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.conciliacion.diferencia', 0)
            ->assertJsonPath('data.stops.0.status', 'pending')->assertJsonPath('data.stops.0.visited_at', null);

        // Comprueba que el recuento en cero solo resuelve la alerta de cierre.
        $this->assertDatabaseCount('egg_stock_transactions', 0);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->getJson('/api/v1/alertas-operativas?urgencia=medio')->assertOk()->assertJsonCount(0, 'data');
    }

    private function signInDriver(): User
    {
        config(['identity.pin.pepper' => 'test-only-temporary-value']);
        $driver = User::factory()->create([
            'operation_pin_hash' => app(PinHasher::class)->hash('0007'),
            'pin_pepper_version' => config('identity.pin.pepper_version'),
        ]);
        $driver->roles()->firstOrFail()->givePermissionTo(array_map(
            fn (string $permission) => Permission::findOrCreate($permission, 'web'),
            ['can_start_deliveries', 'can_view_own_deliveries', 'can_update_own_deliveries'],
        ));
        Sanctum::actingAs($driver, ['api:access']);

        return $driver;
    }

    private function signInAdmin(): User
    {
        $admin = User::factory()->create();
        $role = Role::findOrCreate('admin', 'web');
        foreach (['can_view_delivery_history', 'can_view_notifications'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $admin->syncRoles([$role]);
        Sanctum::actingAs($admin, ['api:access']);

        return $admin;
    }

    /** @param list<array<string,mixed>> $items */
    private function start(ProductionUnit $unit, array $items): TestResponse
    {
        return $this->postJson('/api/v1/repartos', [
            'production_unit_id' => $unit->id, 'vehicle_id' => Vehicle::factory()->create()->public_id,
            'items' => $items, 'pin' => '0007',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    }
}
