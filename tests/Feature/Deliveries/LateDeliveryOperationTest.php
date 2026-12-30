<?php

namespace Tests\Feature\Deliveries;

use App\Models\CustomersAndAccounts\Customer;
use App\Models\CustomersAndAccounts\CustomerAccountMovement;
use App\Models\Deliveries\Delivery;
use App\Models\IdentityAndAccess\Role;
use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggType;
use App\Models\Notifications\OperationalAlert;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class LateDeliveryOperationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string OCCURRENCE = '2026-12-27T23:58:00-03:00';

    /** Revisa una venta con pago parcial y un segundo cobro con su propia identidad. */
    public function test_late_sale_and_linked_payment_post_only_after_review(): void
    {
        // Prepara un reparto con variante y precio de carga histórico.
        $type = EggType::factory()->create();
        $color = EggColor::factory()->create();
        $unit = EggPresentation::query()->where('code', 'maple')->firstOrFail();
        $price = $unit->prices()->create(['egg_type_id' => $type->id, 'egg_color_id' => $color->id, 'unit_price' => 330]);
        $item = ['unit' => 'maple', 'eggs_per_unit' => 30, 'egg_type_id' => $type->id, 'egg_color_id' => $color->id];
        [$driver, $admin, $delivery, $path] = $this->closedDelivery([[
            ...$item, 'amount' => '2', 'label' => 'Maple', 'load_line_id' => Str::ulid()->toString(), 'presentation_id' => 'maple',
            'egg_type_name' => $type->name, 'egg_color_name' => $color->name, 'unit_price' => 330, 'default_unit_price' => 100,
            'currency' => 'UYU', 'price_source' => 'specific',
        ]]);
        $customer = Customer::factory()->withAccount()->create();
        $price->update(['unit_price' => 500]);

        // Sincroniza a las 00:05 la venta de las 23:58 y su cobro parcial en efectivo.
        Sanctum::actingAs($driver, ['api:access']);
        $key = Str::uuid()->toString();
        $sale = $this->sale($customer, $key, [...$item, 'amount' => '1'], ['amount' => '100.000', 'payment_method' => 'cash']);
        $receipt = $this->command($path.'/entregas', $sale, $key)->assertAccepted()
            ->assertJsonPath('data.ocurrida_en', '2026-12-28T02:58:00.000000Z')
            ->assertJsonPath('data.recibida_en', '2026-12-28T03:05:00.000000Z')->json('data.id');
        $this->command($path.'/entregas', $sale, $key)->assertAccepted()->assertJsonPath('data.id', $receipt);
        $this->command($path.'/entregas', [...$sale, 'notes' => 'Otros datos'], $key)->assertConflict();
        $payment = $this->payment($path, $customer, '50', $key);
        $this->getJson($path.'/operaciones-tardias')->assertForbidden();
        $this->review($path, $receipt, 'aprobar')->assertForbidden();

        // Admin verifica los comprobantes. Los pendientes carecen de movimientos y bloquean la conciliación.
        Sanctum::actingAs($admin, ['api:access']);
        $this->assertDatabaseCount('customer_account_movements', 0);
        $this->assertDatabaseCount('egg_stock_transactions', 0);
        $this->getJson($path)->assertOk()->assertJsonPath('data.operaciones_tardias_pendientes', 2)
            ->assertJsonPath('data.financial_summary.collected_amount', '0.000');
        $this->getJson($path.'/operaciones-tardias?estado=pending')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.comprobante.sale.items.0.unit_price', 330);
        $this->getJson('/api/v1/alertas-operativas?urgencia=medio')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.titulo', 'Reparto cerrado con ventas o cobros pendientes de revisión');
        $this->command($path.'/conciliacion', ['returned_quantity' => 0])->assertConflict();
        $paymentDecision = Str::uuid()->toString();
        $this->review($path, $payment, 'aprobar', $paymentDecision)->assertConflict();

        // Aprueba la venta y después el segundo cobro. El cargo y los pagos conservan entradas independientes.
        $this->at('2026-12-28T00:08:00-03:00');
        $saleDecision = Str::uuid()->toString();
        $this->review($path, $receipt, 'aprobar', $saleDecision)->assertOk()
            ->assertJsonPath('data.revisada_en', '2026-12-28T03:08:00.000000Z');
        $this->review($path, $receipt, 'aprobar', $saleDecision)->assertOk();
        $this->review($path, $receipt, 'aprobar')->assertConflict();
        $this->review($path, $payment, 'aprobar', $paymentDecision)->assertOk();
        $movements = CustomerAccountMovement::query()->orderBy('id')->get();
        $this->assertSame(['330.000', '-100.000', '-50.000'], $movements->pluck('amount')->all());
        $this->assertSame(2, $movements->pluck('customer_operation_id')->unique()->count());
        $this->assertSame(1, $movements->pluck('delivery_stop_id')->unique()->count());
        $this->assertSame('2026-12-28T02:58:00.000000Z', $movements->first()->occurred_at->toISOString());
        $this->getJson($path)->assertOk()->assertJsonPath('data.financial_summary.collected_amount', '150.000')
            ->assertJsonPath('data.closed_financial_summary.collected_amount', '0.000')
            ->assertJsonPath('data.closed_financial_summary.merchandise_amount', '0.000');
        $this->postJson('/api/v1/reportes/deliveries.collections/previsualizaciones', ['from' => '2026-12-27', 'to' => '2026-12-27'])
            ->assertOk()->assertJsonPath('data.rows.0.paid_at_delivery', '150.000')
            ->assertJsonPath('data.rows.0.outstanding_at_delivery', '180.000');

        // Confirma los 30 huevos físicos restantes y resuelve el episodio vigente.
        $this->command($path.'/conciliacion', ['returned_items' => [[...$item, 'amount' => '1']],
            'return_production_unit_id' => $delivery->production_unit_id])->assertOk()->assertJsonPath('data.returned_quantity', 30);
        $this->assertDatabaseCount('egg_stock_transactions', 1);
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->assertNotNull(OperationalAlert::query()->firstOrFail()->resolved_at);
    }

    /** Limita los eventos al corte y separa el cobro independiente de una venta rechazada. */
    public function test_rejected_sale_blocks_linked_payment_but_not_an_independent_payment(): void
    {
        // Prepara la venta fiada de un reparto cerrado y comprueba las fechas admitidas.
        [$driver, $admin, , $path] = $this->closedDelivery();
        $customer = Customer::factory()->withAccount()->create();
        Sanctum::actingAs($driver, ['api:access']);
        $key = Str::uuid()->toString();
        $sale = $this->sale($customer, $key, $this->eggs(), ['amount' => '0']);
        $this->command($path.'/entregas', [...$sale, 'occurred_at' => '2026-12-28T00:00:00-03:00'], $key)->assertConflict();
        $this->command($path.'/entregas', [...$sale, 'occurred_at' => '2026-12-27T23:39:59-03:00'], $key)->assertConflict();
        $this->command($path.'/entregas', array_diff_key($sale, ['occurred_at' => true]), $key)->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $receipt = $this->command($path.'/entregas', $sale, $key)->assertAccepted()->json('data.id');
        $linked = $this->payment($path, $customer, '8', $key);
        $independent = $this->payment($path, $customer, '20');

        // Rechaza la venta con motivo y distingue los efectos de ambos cobros.
        Sanctum::actingAs($admin, ['api:access']);
        $this->review($path, $receipt, 'rechazar')->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->review($path, $receipt, 'rechazar', reason: 'El cliente no recibió mercadería.')->assertOk();
        $this->review($path, $linked, 'aprobar')->assertConflict();
        $this->review($path, $linked, 'rechazar', reason: 'Se rechazó la venta vinculada.')->assertOk();
        $this->review($path, $independent, 'aprobar')->assertOk();
        $this->assertDatabaseCount('delivery_stops', 0);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseHas('customer_account_movements', ['amount' => '-20.000', 'delivery_stop_id' => null]);
        $this->assertDatabaseHas('activity_log', ['event' => 'delivery_offline_operation_rejected', 'causer_id' => $admin->id]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.financial_summary.collected_amount', '20.000');
    }

    /** Una venta fiada tardía puede explicar una diferencia después de la devolución física. */
    public function test_sale_reopens_the_same_alert_without_duplicating_an_existing_return(): void
    {
        // Confirma un retorno físico inicial con diferencia.
        [$driver, $admin, $delivery, $path] = $this->closedDelivery();
        $customer = Customer::factory()->withAccount()->create();
        $physical = ['returned_quantity' => 30, 'return_production_unit_id' => $delivery->production_unit_id];
        Sanctum::actingAs($admin, ['api:access']);
        $this->command($path.'/conciliacion', [...$physical, 'motivo_diferencia' => 'Treinta huevos por verificar.'])->assertOk();
        $episode = OperationalAlert::query()->firstOrFail();
        $this->assertNotNull($episode->resolved_at);

        // Recibe y aprueba la venta. El recuento previo se confirma de nuevo sin otro ingreso.
        Sanctum::actingAs($driver, ['api:access']);
        $key = Str::uuid()->toString();
        $receipt = $this->command($path.'/entregas', $this->sale($customer, $key, $this->eggs(), ['amount' => '0']), $key)
            ->assertAccepted()->json('data.id');
        $this->assertNull($episode->refresh()->resolved_at);
        Sanctum::actingAs($admin, ['api:access']);
        $this->review($path, $receipt, 'aprobar')->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.conciliacion_pendiente', true);
        $this->command($path.'/conciliacion', $physical)->assertOk()->assertJsonPath('data.conciliacion.diferencia', 0);

        // Comprueba el cargo único, el retorno único y la resolución de ambas proyecciones.
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseHas('customer_account_movements', ['type' => 'sale_charge', 'amount' => '90.000']);
        $this->assertDatabaseCount('egg_stock_transactions', 1);
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->assertDatabaseCount('app_notifications', 1);
        $this->assertNotNull($episode->refresh()->resolved_at);
    }

    /** @param list<array<string,mixed>>|null $items @return array{User,User,Delivery,string} */
    private function closedDelivery(?array $items = null): array
    {
        $this->at('2026-12-27T23:40:00-03:00');
        $driver = User::factory()->create();
        $driver->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_update_own_deliveries', 'web'));
        $admin = User::factory()->create();
        $role = Role::findOrCreate('admin', 'web');
        foreach (['can_view_delivery_history', 'can_view_notifications'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $admin->syncRoles([$role]);
        $delivery = Delivery::factory()->create(['driver_id' => $driver->id, 'loaded_quantity' => 60]);
        $delivery->loads()->create(['production_unit_id' => $delivery->production_unit_id, 'quantity' => 60, 'items' => $items,
            'idempotency_key' => Str::uuid()->toString(), 'created_by' => $driver->id, 'occurred_at' => $delivery->started_at]);
        $this->at('2026-12-28T00:05:00-03:00');
        $this->artisan('repartos:cerrar-vencidos')->assertSuccessful();

        return [$driver, $admin, $delivery, '/api/v1/repartos/'.$delivery->public_id];
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time));
    }

    /** @param array<string,mixed> $item @param array<string,mixed> $payment @return array<string,mixed> */
    private function sale(Customer $customer, string $key, array $item, array $payment): array
    {
        return ['client_reference' => $customer->public_id, 'client_event_id' => $key, 'status' => 'delivered',
            'accounting_version' => 2, 'items' => [$item], 'payment' => $payment, 'occurred_at' => self::OCCURRENCE];
    }

    private function payment(string $path, Customer $customer, string $total, ?string $link = null): string
    {
        $key = Str::uuid()->toString();
        $payload = ['client_reference' => $customer->public_id, 'client_event_id' => $key, 'amount' => $total,
            'payment_method' => 'cash', 'occurred_at' => self::OCCURRENCE];
        if ($link !== null) {
            $payload['venta_evento_id'] = $link;
        }
        $receipt = $this->command($path.'/cobros', $payload, $key)->assertAccepted()->json('data.id');
        $this->command($path.'/cobros', $payload, $key)->assertAccepted()->assertJsonPath('data.id', $receipt);

        return $receipt;
    }

    /** @return array{unit:string,eggs_per_unit:int,amount:string,unit_price:int} */
    private function eggs(): array
    {
        return ['unit' => 'huevo', 'eggs_per_unit' => 1, 'amount' => '30', 'unit_price' => 3];
    }

    private function review(string $path, string $receipt, string $decision, ?string $key = null, ?string $reason = null): TestResponse
    {
        return $this->command($path.'/operaciones-tardias/'.$receipt.'/revision', ['decision' => $decision, 'motivo' => $reason], $key);
    }

    /** @param array<string,mixed> $body */
    private function command(string $path, array $body, ?string $key = null): TestResponse
    {
        return $this->postJson($path, $body, ['Idempotency-Key' => $key ?? Str::uuid()->toString()]);
    }
}
