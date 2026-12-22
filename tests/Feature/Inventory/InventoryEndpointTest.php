<?php

namespace Tests\Feature\Inventory;

use App\Enums\SuppliersAndCatalogs\BaseUnit;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockLocation;
use App\Models\SuppliersAndCatalogs\Product;
use App\Models\SuppliersAndCatalogs\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class InventoryEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_duplicate_receipt_lines_do_not_change_stock_or_consume_the_operation_key(): void
    {
        [, $product, $location, $supplier] = $this->inventoryScenario();
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $line = ['product_id' => $product->id, 'stock_location_id' => $location->id, 'quantity' => '2.000000'];
        $url = '/api/v1/inventory/receipts';
        $this->postJson($url, ['supplier_id' => $supplier->id, 'lines' => [$line, $line]], $headers)->assertConflict();
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('stock_balances', 0);
        $this->assertDatabaseMissing('activity_log', ['event' => 'inventory_movement_recorded']);
        $this->postJson($url, ['supplier_id' => $supplier->id, 'lines' => [$line]], $headers)->assertCreated();
        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $product->id, 'stock_location_id' => $location->id, 'on_hand_quantity' => '2.000000',
        ]);
    }

    // Flujo: ingresa y retira stock; verifica saldo, ledger y auditoría.
    public function test_receipt_and_issue_update_the_projection_and_ledger(): void
    {
        [$actor, $producto, $location, $proveedor] = $this->inventoryScenario();
        $receiveKey = (string) Str::uuid();

        // Acción 1: registra el ingreso de 10,5 unidades al almacén.
        $this->postJson('/api/v1/inventory/receipts', [
            'supplier_id' => $proveedor->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '10.500000']],
            'occurred_at' => '2026-08-31T17:00',
        ], ['Idempotency-Key' => $receiveKey])->assertCreated()
            ->assertJsonPath('data.created_by', $actor->getKey())
            ->assertJsonPath('data.created_by_name', $actor->name);

        // Acción 2: registra la salida de 2,5 unidades.
        $this->postJson('/api/v1/inventory/issues', [
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '2.500000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.created_by_name', $actor->name);

        // Verificación: confirma saldo proyectado, movimientos y auditoría.
        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $producto->getKey(),
            'stock_location_id' => $location->getKey(),
            'on_hand_quantity' => '8.000000',
        ]);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertDatabaseHas('activity_log', ['event' => 'inventory_movement_recorded', 'causer_id' => $actor->getKey()]);

        // Verificación: la API expone únicamente el saldo disponible y no campos de reservas.
        $this->getJson('/api/v1/inventory/balances')
            ->assertOk()
            ->assertJsonPath('data.0.available_quantity', '8.000000')
            ->assertJsonStructure(['data' => [['stock_location' => ['poultry_house_name']]]])
            ->assertJsonPath('data.0.stock_location.poultry_house_name', null)
            ->assertJsonMissingPath('data.0.physical_quantity')
            ->assertJsonMissingPath('data.0.reserved_quantity');
    }

    // Flujo: repite el mismo ingreso; verifica que la idempotencia evita duplicados.
    public function test_replaying_the_same_idempotency_key_does_not_duplicate_stock(): void
    {
        [$actor, $producto, $location, $proveedor] = $this->inventoryScenario();
        $key = (string) Str::uuid();
        $payload = [
            'supplier_id' => $proveedor->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '4.000000']],
        ];

        // Acción 1: procesa el ingreso y guarda su resultado idempotente.
        $first = $this->postJson('/api/v1/inventory/receipts', $payload, ['Idempotency-Key' => $key])->assertCreated();

        // Acción 2: repite exactamente la misma solicitud.
        $second = $this->postJson('/api/v1/inventory/receipts', $payload, ['Idempotency-Key' => $key])->assertCreated();

        // Verificación: confirma replay del mismo movimiento sin duplicar efectos.
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $first->assertJsonPath('data.created_by_name', $actor->name);
        $second->assertJsonPath('data.created_by_name', $actor->name);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('stock_balances', ['on_hand_quantity' => '4.000000']);
        $this->assertDatabaseCount('activity_log', 1);
    }

    // Flujo: consulta responsables vigentes, dados de baja y ausentes sin atribuir movimientos al lector.
    public function test_movement_reads_expose_current_responsible_names_including_deleted_users(): void
    {
        // Preparación: autentica un lector distinto de los responsables de los movimientos.
        $reader = User::factory()->create(['name' => 'Lector de inventario']);
        $reader->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_view_inventory', 'web'));
        Sanctum::actingAs($reader, ['*']);
        $responsible = User::factory()->create(['name' => 'Ana Original']);
        $deletedResponsible = User::factory()->create(['name' => 'Luis Histórico']);
        $movement = InventoryMovement::factory()->for($responsible, 'creator')->create([
            'occurred_at' => '2026-10-25T15:00:00Z',
        ]);
        $historicalMovement = InventoryMovement::factory()->for($deletedResponsible, 'creator')->create([
            'occurred_at' => '2026-10-24T15:00:00Z',
        ]);
        $systemMovement = InventoryMovement::factory()->create([
            'created_by' => null,
            'occurred_at' => '2026-10-23T15:00:00Z',
        ]);

        // Mutación: cambia el nombre vigente y da de baja al otro responsable conservando el historial.
        $responsible->update(['name' => 'Ana Actualizada']);
        $deletedResponsible->delete();

        // Consulta: el listado conserva IDs y nombres; las operaciones sin usuario devuelven null.
        $this->getJson('/api/v1/inventory/movements')->assertOk()
            ->assertJsonStructure(['data' => [['created_by', 'created_by_name']]])
            ->assertJsonPath('data.0.id', $movement->getKey())
            ->assertJsonPath('data.0.created_by', $responsible->getKey())
            ->assertJsonPath('data.0.created_by_name', 'Ana Actualizada')
            ->assertJsonPath('data.1.id', $historicalMovement->getKey())
            ->assertJsonPath('data.1.created_by', $deletedResponsible->getKey())
            ->assertJsonPath('data.1.created_by_name', 'Luis Histórico')
            ->assertJsonPath('data.2.id', $systemMovement->getKey())
            ->assertJsonPath('data.2.created_by', null)
            ->assertJsonPath('data.2.created_by_name', null);

        // Consulta: cada detalle utiliza la misma representación del responsable que el listado.
        foreach ([[$movement, 'Ana Actualizada'], [$historicalMovement, 'Luis Histórico'], [$systemMovement, null]] as [$item, $name]) {
            $this->getJson('/api/v1/inventory/movements/'.$item->getKey())->assertOk()
                ->assertJsonStructure(['data' => ['created_by_name']])
                ->assertJsonPath('data.created_by', $item->created_by)
                ->assertJsonPath('data.created_by_name', $name);
        }
    }

    // Flujo: reutiliza la clave con otro payload; verifica el conflicto sin cambios extra.
    public function test_reusing_an_idempotency_key_with_different_payload_returns_conflict(): void
    {
        [, $producto, $location, $proveedor] = $this->inventoryScenario();
        $key = (string) Str::uuid();
        $basePayload = [
            'supplier_id' => $proveedor->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '4.000000']],
        ];

        // Acción 1: procesa el payload original con la clave.
        $this->postJson('/api/v1/inventory/receipts', $basePayload, ['Idempotency-Key' => $key])->assertCreated();

        // Acción 2: reutiliza la clave con una cantidad distinta.
        $this->postJson('/api/v1/inventory/receipts', [
            ...$basePayload,
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '5.000000']],
        ], ['Idempotency-Key' => $key])->assertConflict();

        // Verificación: confirma conflicto y conserva el primer saldo.
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseHas('stock_balances', ['on_hand_quantity' => '4.000000']);
    }

    // Flujo: intenta retirar más stock del disponible; verifica conflicto y rollback.
    public function test_issue_with_insufficient_stock_returns_conflict_without_a_movement(): void
    {
        [, $producto, $location] = $this->inventoryScenario();

        // Acción: intenta retirar una cantidad superior al stock disponible.
        $this->postJson('/api/v1/inventory/issues', [
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '1.000000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertConflict();

        // Verificación: confirma que el conflicto no crea movimientos.
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertDatabaseCount('inventory_movement_lines', 0);
    }

    // Flujo: transfiere, ajusta y revierte stock; verifica la proyección final por ubicación.
    public function test_transfer_adjustment_and_reversal_keep_the_projection_consistent(): void
    {
        [$actor, $producto, $origin, $proveedor] = $this->inventoryScenario();

        // Preparación: crea la ubicación destino para la transferencia.
        $destination = StockLocation::factory()->create();

        // Acción 1: recibe diez unidades en la ubicación de origen.
        $this->postJson('/api/v1/inventory/receipts', [
            'supplier_id' => $proveedor->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $origin->getKey(), 'quantity' => '10.000000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        // Acción 2: transfiere tres unidades a la ubicación destino.
        $transfer = $this->postJson('/api/v1/inventory/transfers', [
            'lines' => [['product_id' => $producto->getKey(), 'from_stock_location_id' => $origin->getKey(), 'to_stock_location_id' => $destination->getKey(), 'quantity' => '3.000000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        // Verificación intermedia: confirma la distribución tras la transferencia.
        $this->assertDatabaseHas('stock_balances', ['product_id' => $producto->getKey(), 'stock_location_id' => $origin->getKey(), 'on_hand_quantity' => '7.000000']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $producto->getKey(), 'stock_location_id' => $destination->getKey(), 'on_hand_quantity' => '3.000000']);

        // Acción 3: ajusta el saldo de origen al conteo físico.
        $this->postJson('/api/v1/inventory/adjustments', [
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $origin->getKey(), 'counted_quantity' => '6.000000']],
            'reason' => 'Conteo físico',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        // Verificación intermedia: confirma el conteo ajustado en origen.
        $this->assertDatabaseHas('stock_balances', ['product_id' => $producto->getKey(), 'stock_location_id' => $origin->getKey(), 'on_hand_quantity' => '6.000000']);

        // Acción 4: revierte la transferencia original.
        $this->postJson('/api/v1/inventory/movements/'.$transfer->json('data.id').'/reversals', [
            'reason' => 'Corrección de transferencia',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.created_by_name', $actor->name);

        // Verificación final: confirma que la reversión conserva una proyección coherente.
        $this->assertDatabaseHas('stock_balances', ['product_id' => $producto->getKey(), 'stock_location_id' => $origin->getKey(), 'on_hand_quantity' => '9.000000']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $producto->getKey(), 'stock_location_id' => $destination->getKey(), 'on_hand_quantity' => '0.000000']);
    }

    // Flujo: intenta usar un endpoint retirado y verifica que no existe ningún flujo de reservas.
    public function test_reservation_endpoints_are_not_available(): void
    {
        $this->getJson('/api/v1/inventory/reservas')->assertNotFound();
        $this->postJson('/api/v1/inventory/reservas')->assertNotFound();
    }

    // Flujo: intenta fraccionar un producto por unidad; verifica rechazo sin movimiento.
    public function test_fractional_quantity_is_rejected_for_unit_products(): void
    {
        [, $producto, $location, $proveedor] = $this->inventoryScenario();

        // Acción 1: configura el producto como una unidad indivisible.
        $producto->update(['base_unit' => BaseUnit::Unit]);

        // Acción 2: intenta ingresar una cantidad fraccionaria.
        $this->postJson('/api/v1/inventory/receipts', [
            'supplier_id' => $proveedor->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '1.500000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertConflict();

        // Verificación: confirma que la validación no crea movimientos.
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    // Flujo: recibe stock y actualiza el mínimo; verifica el cambio mediante la política.
    public function test_stock_minimum_is_updated_through_the_balance_policy(): void
    {
        [, $producto, $location, $proveedor] = $this->inventoryScenario();

        // Acción 1: recibe stock para crear el saldo administrable.
        $this->postJson('/api/v1/inventory/receipts', [
            'supplier_id' => $proveedor->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => $location->getKey(), 'quantity' => '5.000000']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        // Acción 2: consulta el saldo creado.
        $balance = StockBalance::query()->firstOrFail();

        // Acción 3: actualiza el stock mínimo mediante su endpoint de política.
        $this->patchJson('/api/v1/inventory/balances/'.$balance->getKey().'/minimum-stock', [
            'minimum_quantity' => '6.000000',
        ])->assertOk();

        // Verificación: confirma el nuevo mínimo persistido.
        $this->assertDatabaseHas('stock_balances', ['id' => $balance->getKey(), 'minimum_quantity' => '6.000000']);
    }

    /** @return array{0:User, 1:Product, 2:StockLocation, 3:Supplier} */
    private function inventoryScenario(): array
    {
        $actor = User::factory()->create();
        foreach (['can_view_inventory', 'can_move_inventory', 'can_adjust_inventory', 'can_manage_inventory'] as $permission) {
            $actor->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        Sanctum::actingAs($actor, ['*']);

        return [$actor, Product::factory()->create(), StockLocation::factory()->create(), Supplier::factory()->create()];
    }
}
