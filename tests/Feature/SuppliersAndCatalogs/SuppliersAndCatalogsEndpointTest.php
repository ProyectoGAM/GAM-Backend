<?php

namespace Tests\Feature\SuppliersAndCatalogs;

use App\Models\Geography\Locality;
use App\Models\Inventory\StockLocation;
use App\Models\SuppliersAndCatalogs\Product;
use App\Models\SuppliersAndCatalogs\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class SuppliersAndCatalogsEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_supplier_directory_filters_paginates_and_exposes_the_associated_locality(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['can_view_suppliers', 'can_manage_suppliers']), ['*']);
        $locality = Locality::factory()->create();
        $supplierId = $this->postJson('/api/v1/suppliers', [
            'name' => 'North Alpha', 'address' => 'Rural road 10', 'locality_id' => $locality->id,
        ])->assertCreated()->json('data.id');
        $second = Supplier::factory()->create(['name' => 'North Beta']);
        Supplier::factory()->create(['name' => 'North Closed', 'status' => 'inactive']);
        Supplier::factory()->create(['name' => 'South Alpha']);

        $query = '/api/v1/suppliers?search=nOrTh&status=active&per_page=1';
        $this->getJson($query)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $supplierId);
        $this->getJson($query.'&page=2')->assertOk()->assertJsonPath('data.0.id', $second->id);
        $this->getJson('/api/v1/suppliers/'.$supplierId)->assertOk()
            ->assertJsonPath('data.locality.id', $locality->id)
            ->assertJsonPath('data.address', 'Rural road 10');
    }

    public function test_supplier_partial_update_and_status_change_are_persisted_and_audited(): void
    {
        $actor = $this->userWithPermissions(['can_manage_suppliers']);
        Sanctum::actingAs($actor, ['*']);
        $supplier = Supplier::factory()->create(['address' => 'Old address']);
        $duplicate = Supplier::factory()->create(['name' => 'Other Supplier']);
        $url = '/api/v1/suppliers/'.$supplier->id;

        $this->patchJson($url, ['name' => '  OTHER SUPPLIER  '])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'name' => $supplier->name]);
        $this->patchJson($url, ['name' => 'North Supplier'])->assertOk()
            ->assertJsonPath('data.name', 'North Supplier')->assertJsonPath('data.address', 'Old address');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'normalized_name' => 'north supplier']);
        $this->assertDatabaseHas('suppliers', ['id' => $duplicate->id, 'name' => 'Other Supplier']);
        $this->patchJson($url.'/status', ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'status' => 'inactive']);
        foreach (['supplier_updated', 'supplier_status_changed'] as $event) {
            $this->assertDatabaseHas('activity_log', ['event' => $event, 'subject_id' => $supplier->id, 'causer_id' => $actor->id]);
        }
    }

    // Flujo: crea un proveedor y verifica persistencia, normalización y auditoría.
    public function test_valid_supplier_payload_creates_supplier_and_audit_entry(): void
    {
        // Preparación: autentica al usuario con permiso de gestión.
        $actor = $this->userWithPermissions(['can_manage_suppliers']);
        Sanctum::actingAs($actor, ['*']);

        // Acción: registra el proveedor mediante la API.
        $response = $this->postJson('/api/v1/suppliers', [
            'name' => 'Supplier Norte',
            'address' => 'Camino Rural 10',
        ])->assertCreated()->assertJsonPath('data.name', 'Supplier Norte');

        $supplierId = (int) $response->json('data.id');

        // Verificación: confirma datos normalizados y auditoría del alta.
        $this->assertDatabaseHas('suppliers', ['id' => $supplierId, 'normalized_name' => 'supplier norte', 'status' => 'active']);
        $this->assertDatabaseHas('activity_log', ['event' => 'supplier_created', 'subject_id' => $supplierId, 'causer_id' => $actor->getKey()]);
    }

    // Flujo: crea un producto de catálogo y verifica su tipo, unidad y persistencia.
    #[DataProvider('creatableProducts')]
    public function test_valid_product_payload_creates_flexible_catalog_item(string $kind, string $unit): void
    {
        // Preparación: autentica al usuario con permiso de gestión de products.
        Sanctum::actingAs($this->userWithPermissions(['can_manage_products']), ['*']);

        // Acción: registra el producto del catálogo.
        $this->postJson('/api/v1/products', [
            'sku' => 'PRODUCTO-1',
            'name' => 'Producto de catálogo',
            'kind' => $kind,
            'base_unit' => $unit,
            'stock_tracked' => true,
        ])->assertCreated()
            ->assertJsonPath('data.kind', $kind)
            ->assertJsonPath('data.base_unit', $unit);

        // Verificación: confirma SKU y nombre normalizado persistidos.
        $this->assertDatabaseHas('products', ['sku' => 'PRODUCTO-1', 'normalized_name' => 'producto de catálogo', 'kind' => $kind, 'base_unit' => $unit]);
        $this->assertDatabaseHas('activity_log', ['event' => 'product_created']);
    }

    /** @return array<string, array{string, string}> */
    public static function creatableProducts(): array
    {
        return ['insumo' => ['supply', 'unit'], 'materia prima' => ['raw_material', 'g'], 'otros' => ['other', 'unit']];
    }

    // Flujo: autentica un usuario sin permiso y verifica que el alta es prohibida.
    public function test_authenticated_user_without_manage_permission_receives_forbidden(): void
    {
        // Preparación: autentica un usuario sin permisos de gestión.
        Sanctum::actingAs(User::factory()->create(), ['*']);

        // Acción: intenta crear un proveedor.
        $this->postJson('/api/v1/suppliers', ['name' => 'Supplier', 'address' => 'Dirección'])->assertForbidden();
    }

    // Flujo: crea un proveedor duplicado y verifica el error de validación.
    public function test_duplicate_supplier_name_returns_validation_error(): void
    {
        // Preparación: persiste el proveedor original y autentica al gestor.
        Supplier::factory()->create(['name' => 'Supplier Único']);
        Sanctum::actingAs($this->userWithPermissions(['can_manage_suppliers']), ['*']);

        // Acción: intenta repetir el nombre con distinta capitalización.
        $this->postJson('/api/v1/suppliers', ['name' => ' supplier único ', 'address' => 'Otra dirección'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    // Flujo: crea un producto con SKU duplicado y verifica el error de validación.
    public function test_duplicate_product_sku_returns_validation_error(): void
    {
        // Preparación: persiste el SKU original y autentica al gestor.
        Product::factory()->create(['sku' => 'SKU-1']);
        Sanctum::actingAs($this->userWithPermissions(['can_manage_products']), ['*']);

        // Acción: intenta crear otro producto con el mismo SKU.
        $this->postJson('/api/v1/products', ['sku' => 'SKU-1', 'name' => 'Otro', 'kind' => 'supply', 'base_unit' => 'unit'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sku']);
    }

    // Flujo: cambia la unidad antes del primer movimiento y verifica que luego queda bloqueada.
    public function test_product_unit_can_change_before_first_movement_but_not_afterwards(): void
    {
        // Preparación: crea un producto en kilogramos y autentica los permisos requeridos.
        $actor = $this->userWithPermissions(['can_manage_products', 'can_move_inventory']);
        Sanctum::actingAs($actor, ['*']);
        $producto = Product::factory()->create(['base_unit' => 'kg']);

        // Acción 1: cambia la unidad antes de registrar movimientos.
        $this->patchJson('/api/v1/products/'.$producto->getKey(), ['base_unit' => 'unit'])
            ->assertOk()
            ->assertJsonPath('data.base_unit', 'unit');

        // Acción 2: registra el primer movimiento del producto.
        $this->postJson('/api/v1/inventory/receipts', [
            'supplier_id' => Supplier::factory()->create()->getKey(),
            'lines' => [['product_id' => $producto->getKey(), 'stock_location_id' => StockLocation::factory()->create()->getKey(), 'quantity' => '2']],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        // Acción 3: intenta cambiar la unidad después del primer movimiento.
        $this->patchJson('/api/v1/products/'.$producto->getKey(), ['base_unit' => 'kg'])
            ->assertConflict();
    }

    /** @param list<string> $permissions */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            $user->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
