<?php

namespace Database\Seeders;

use App\Actions\Inventory\PrepareStockStorageAction;
use App\Enums\FarmStructure\PoultryHouseStatus;
use App\Enums\FarmStructure\ProductionUnitStatus;
use App\Enums\Inventory\InventoryMovementType;
use App\Enums\Inventory\StockLocationStatus;
use App\Enums\ReportingAndAnalytics\ReportExportFormat;
use App\Enums\ReportingAndAnalytics\ReportExportStatus;
use App\Enums\SuppliersAndCatalogs\BaseUnit;
use App\Enums\SuppliersAndCatalogs\ProductKind;
use App\Enums\SuppliersAndCatalogs\ProductStatus;
use App\Enums\SuppliersAndCatalogs\SupplierStatus;
use App\Models\FarmStructure\PoultryHouse;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\Geography\Department;
use App\Models\Geography\Locality;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryMovementLine;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockLocation;
use App\Models\ReportingAndAnalytics\ReportExport;
use App\Models\ReportingAndAnalytics\ReportPreset;
use App\Models\SuppliersAndCatalogs\Product;
use App\Models\SuppliersAndCatalogs\Supplier;
use App\Models\User;
use App\Services\ReportingAndAnalytics\ReportExportWriter;
use App\Services\ReportingAndAnalytics\ReportQueryNormalizer;
use App\Services\ReportingAndAnalytics\ReportSourceRegistry;
use Database\Seeders\CustomersAndAccounts\CustomersDemoSeeder;
use Database\Seeders\CustomersAndAccounts\SanJoseCustomersDemoSeeder;
use Database\Seeders\Deliveries\DeliveriesDemoSeeder;
use Database\Seeders\FarmStructure\MaintenanceDemoSeeder;
use Database\Seeders\IdentityAndAccess\RoleDemoSeeder;
use Database\Seeders\IdentityAndAccess\SharedUserDemoSeeder;
use Database\Seeders\Inventory\DefenseFeedBalanceDemoSeeder;
use Database\Seeders\Inventory\EggPresentationPricesDemoSeeder;
use Database\Seeders\Inventory\FeedManufactureDemoSeeder;
use Database\Seeders\Inventory\FeedRecipeDemoSeeder;
use Database\Seeders\Inventory\FeedStockDemoSeeder;
use Database\Seeders\Inventory\FlockFeedingDemoSeeder;
use Database\Seeders\Inventory\FlockFeedingDesignDemoSeeder;
use Database\Seeders\Inventory\HealthStockDemoSeeder;
use Database\Seeders\Lots\DefenseFlockReadinessDemoSeeder;
use Database\Seeders\Lots\EggHistoryDemoSeeder;
use Database\Seeders\Lots\EggProductionDemoSeeder;
use Database\Seeders\Lots\LotsDemoSeeder;
use Database\Seeders\Lots\WeighingDemoSeeder;
use Database\Seeders\Lots\WeighingDesignDemoSeeder;
use Database\Seeders\ManagementPlans\DemoVaccinationHistorySeeder;
use Database\Seeders\ManagementPlans\ManagementPlanDemoSeeder;
use Database\Seeders\Notifications\NotificationsDemoSeeder;
use Database\Seeders\ReportingAndAnalytics\ReportingDemoSeeder;
use Database\Seeders\SuppliersAndCatalogs\MedicineDemoSeeder;
use Database\Seeders\SuppliersAndCatalogs\VaccineDemoSeeder;
use Database\Seeders\Vehicles\VehiclesDemoSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use JsonException;

final class LocalDemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') && ! (app()->environment('production') && config('app.demo_db_reset_enabled'))) {
            return;
        }

        $admin = User::query()->where('email', config('auth.admin.email'))->firstOrFail();
        $this->call(RoleDemoSeeder::class);
        $localities = $this->seedLocalities();
        $units = $this->seedProductionUnits($localities);
        $this->call(SharedUserDemoSeeder::class);
        $this->seedPoultryHouses($units);
        $this->call(MaintenanceDemoSeeder::class);
        $this->call(CustomersDemoSeeder::class);
        $this->call(SanJoseCustomersDemoSeeder::class);
        $suppliers = $this->seedSuppliers($localities);
        $this->call(MedicineDemoSeeder::class);
        $products = $this->seedProducts();
        $this->call(VaccineDemoSeeder::class);
        $locations = $this->seedStockLocations($units);
        $this->call(FeedStockDemoSeeder::class);
        $this->call(FeedRecipeDemoSeeder::class);
        $this->call(FeedManufactureDemoSeeder::class);
        $this->call(DefenseFeedBalanceDemoSeeder::class);

        $this->seedBalances($products, $locations);
        $this->seedMovements($admin, $products, $locations, $suppliers);
        $this->seedReports($admin);
        $this->call(ManagementPlanDemoSeeder::class);
        $this->call(LotsDemoSeeder::class);
        $this->call(EggProductionDemoSeeder::class);
        $this->call(WeighingDemoSeeder::class);
        $this->call(FlockFeedingDemoSeeder::class);
        $this->call(ReportingDemoSeeder::class);
        $this->call(EggHistoryDemoSeeder::class);
        $this->call(WeighingDesignDemoSeeder::class);
        $this->call(FlockFeedingDesignDemoSeeder::class);
        app(PrepareStockStorageAction::class)->execute($admin);
        $this->call(HealthStockDemoSeeder::class);
        $this->call(VehiclesDemoSeeder::class);
        $this->call(EggPresentationPricesDemoSeeder::class);
        $this->call(DeliveriesDemoSeeder::class);
        $this->call(DemoVaccinationHistorySeeder::class);
        $this->call(DefenseFlockReadinessDemoSeeder::class);
        $this->call(NotificationsDemoSeeder::class);
    }

    /** @return array<string, Locality> */
    private function seedLocalities(): array
    {
        $localities = [];
        foreach ([
            'Las Piedras' => 'Canelones',
            'Libertad' => 'San José',
            'Melilla' => 'Montevideo',
        ] as $name => $departmentName) {
            $department = Department::query()->firstOrCreate(['name' => $departmentName]);
            $localities[$name] = Locality::query()->firstOrCreate([
                'department_id' => $department->getKey(),
                'name' => $name,
            ]);
        }

        return $localities;
    }

    /** @param array<string, Locality> $localities @return array<string, ProductionUnit> */
    private function seedProductionUnits(array $localities): array
    {
        $definitions = [
            'Granja El Ombú' => ['locality' => 'Las Piedras', 'latitude' => '-34.729000', 'longitude' => '-56.219000'],
            'Granja Santa Clara' => ['locality' => 'Libertad', 'latitude' => '-34.634000', 'longitude' => '-56.618000'],
        ];
        $units = [];

        foreach ($definitions as $name => $definition) {
            $unit = ProductionUnit::query()->firstOrNew([
                'locality_id' => $localities[$definition['locality']]->getKey(),
                'normalized_name' => Str::lower($name),
            ]);
            $unit->forceFill([
                'locality_id' => $localities[$definition['locality']]->getKey(),
                'name' => $name,
                'latitude' => $definition['latitude'],
                'longitude' => $definition['longitude'],
                'status' => ProductionUnitStatus::Active,
            ])->save();
            $units[$name] = $unit;
        }

        return $units;
    }

    /** @param array<string, ProductionUnit> $units */
    private function seedPoultryHouses(array $units): void
    {
        $definitions = [
            ['unit' => 'Granja El Ombú', 'name' => 'Galpón Norte', 'capacity' => 6000, 'status' => PoultryHouseStatus::Operational],
            ['unit' => 'Granja El Ombú', 'name' => 'Galpón Sur', 'capacity' => 4500, 'status' => PoultryHouseStatus::Maintenance],
            ['unit' => 'Granja Santa Clara', 'name' => 'Galpón Ponedoras', 'capacity' => 8000, 'status' => PoultryHouseStatus::Operational],
        ];

        foreach ($definitions as $definition) {
            $house = PoultryHouse::query()->firstOrNew([
                'production_unit_id' => $units[$definition['unit']]->getKey(),
                'normalized_name' => Str::lower($definition['name']),
            ]);
            $house->forceFill([
                'production_unit_id' => $units[$definition['unit']]->getKey(),
                'name' => $definition['name'],
                'type' => 'poultry',
                'bird_capacity' => $definition['capacity'],
                'status' => $definition['status'],
            ])->save();
        }
    }

    /** @param array<string, Locality> $localities @return array<string, Supplier> */
    private function seedSuppliers(array $localities): array
    {
        $definitions = [
            'Agroinsumos del Sur' => ['locality' => 'Las Piedras', 'address' => 'Ruta 5 km 24, Canelones'],
            'NutriAves Uruguay' => ['locality' => 'Melilla', 'address' => 'Camino de los Aromos 1450, Montevideo'],
        ];
        $suppliers = [];

        foreach ($definitions as $name => $definition) {
            $supplier = Supplier::query()->firstOrNew(['normalized_name' => Str::lower($name)]);
            $supplier->forceFill([
                'locality_id' => $localities[$definition['locality']]->getKey(),
                'name' => $name,
                'address' => $definition['address'],
                'status' => SupplierStatus::Active,
            ])->save();
            $suppliers[$name] = $supplier;
        }

        return $suppliers;
    }

    /** @return array<string, Product> */
    private function seedProducts(): array
    {
        $definitions = [
            'corn' => ['sku' => 'MAIZ-025', 'name' => 'Maíz en grano', 'kind' => ProductKind::RawMaterial, 'unit' => BaseUnit::Gram],
            'soy' => ['sku' => 'SOJA-025', 'name' => 'Harina de soja', 'kind' => ProductKind::RawMaterial, 'unit' => BaseUnit::Gram],
            'vaccine' => ['sku' => 'VAC-001', 'name' => 'Vacuna aviar Newcastle', 'kind' => ProductKind::Vaccine, 'unit' => BaseUnit::Dose],
            'disinfectant' => ['sku' => 'DESINF-005', 'name' => 'Desinfectante concentrado', 'kind' => ProductKind::Supply, 'unit' => BaseUnit::Liter],
        ];
        $products = [];

        foreach ($definitions as $key => $definition) {
            $product = Product::query()->firstOrNew(['sku' => $definition['sku']]);
            $product->forceFill([
                'sku' => $definition['sku'],
                'name' => $definition['name'],
                'kind' => $definition['kind'],
                'base_unit' => $definition['unit'],
                'stock_tracked' => $definition['kind'] === ProductKind::Vaccine
                    ? ($product->exists ? $product->stock_tracked : (bool) config('inventory.health_stock_enabled'))
                    : true,
                'status' => ProductStatus::Active,
            ])->save();
            $products[$key] = $product;
        }

        return $products;
    }

    /** @param array<string, ProductionUnit> $units @return array<string, StockLocation> */
    private function seedStockLocations(array $units): array
    {
        $definitions = [
            'ombu_supplies' => ['name' => 'Cámara de insumos - El Ombú', 'unit' => 'Granja El Ombú'],
        ];
        $locations = [];

        foreach ($definitions as $key => $definition) {
            $location = StockLocation::query()->firstOrNew(['normalized_name' => Str::lower($definition['name'])]);
            $location->forceFill([
                'production_unit_id' => $units[$definition['unit']]->getKey(),
                'name' => $definition['name'],
                'status' => StockLocationStatus::Active,
            ])->save();
            $locations[$key] = $location;
        }

        return $locations;
    }

    /** @param array<string, Product> $products @param array<string, StockLocation> $locations */
    private function seedBalances(array $products, array $locations): void
    {
        $balances = [
            ['product' => 'vaccine', 'location' => 'ombu_supplies', 'on_hand' => '120.000000', 'minimum' => '50.000000'],
            ['product' => 'disinfectant', 'location' => 'ombu_supplies', 'on_hand' => '85.500000', 'minimum' => '30.000000'],
        ];

        foreach ($balances as $definition) {
            // Futuro: conservar los datos de demo sin generar stock sanitario mientras esté deshabilitado.
            if (! config('inventory.health_stock_enabled') && in_array($products[$definition['product']]->kind, [ProductKind::Medicine, ProductKind::Vaccine], true)) {
                continue;
            }
            $balance = StockBalance::query()->firstOrNew([
                'product_id' => $products[$definition['product']]->getKey(),
                'stock_location_id' => $locations[$definition['location']]->getKey(),
            ]);
            $balance->forceFill([
                'on_hand_quantity' => $definition['on_hand'],
                'minimum_quantity' => $definition['minimum'],
            ])->save();
        }
    }

    /**
     * Registra movimientos históricos que explican los saldos demo actuales.
     *
     * @param  array<string, Product>  $products
     * @param  array<string, StockLocation>  $locations
     * @param  array<string, Supplier>  $suppliers
     */
    private function seedMovements(User $admin, array $products, array $locations, array $suppliers): void
    {
        $this->saveMovement(
            '00000000-0000-4000-8000-000000000011',
            InventoryMovementType::OpeningBalance,
            null,
            'Carga inicial de existencias al comenzar la temporada.',
            now()->subDays(30),
            [
                $this->movementLine($products['vaccine'], $locations['ombu_supplies'], '150.000000'),
                $this->movementLine($products['disinfectant'], $locations['ombu_supplies'], '100.000000'),
            ],
            $admin,
        );

        $this->saveMovement(
            '00000000-0000-4000-8000-000000000012',
            InventoryMovementType::Receipt,
            $suppliers['Agroinsumos del Sur']->getKey(),
            'Recepción de vacunas y suministros para las dos granjas.',
            now()->subDays(15),
            [
                $this->movementLine($products['vaccine'], $locations['ombu_supplies'], '20.000000'),
            ],
            $admin,
        );

        $this->saveMovement(
            '00000000-0000-4000-8000-000000000013',
            InventoryMovementType::Issue,
            null,
            'Consumo semanal de vacunas y suministros para las granjas.',
            now()->subDays(7),
            [
                $this->movementLine($products['vaccine'], $locations['ombu_supplies'], '-50.000000'),
                $this->movementLine($products['disinfectant'], $locations['ombu_supplies'], '-14.500000'),
            ],
            $admin,
        );

    }

    private function seedReports(User $admin): void
    {
        $sourceKey = 'inventory.stock-balances';
        $query = app(ReportQueryNormalizer::class)->normalize($sourceKey, [
            'columns' => ['product', 'base_unit', 'stock_location', 'available_quantity', 'minimum_quantity'],
            'filters' => [],
            'from' => null,
            'to' => null,
            'sorts' => [['field' => 'product', 'direction' => 'asc']],
            'groupings' => [],
            'metrics' => [],
            'page' => 1,
            'per_page' => 50,
        ]);
        $configuration = $query->toArray();

        $preset = ReportPreset::query()->firstOrNew([
            'user_id' => $admin->getKey(),
            'normalized_name' => Str::lower('Stock disponible por ubicación'),
        ]);
        $preset->forceFill([
            'name' => 'Stock disponible por ubicación',
            'source_key' => $sourceKey,
            'definition_version' => $query->definitionVersion,
            'configuration' => $configuration,
        ])->save();

        try {
            $payloadHash = hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new \RuntimeException('No fue posible preparar la exportación demo.', previous: $exception);
        }

        $export = ReportExport::query()->firstOrNew([
            'user_id' => $admin->getKey(),
            'idempotency_key_hash' => hash('sha256', $admin->getKey().'|local-demo-saldos-2026'),
        ]);
        $export->forceFill([
            'operation_id' => '00000000-0000-4000-8000-000000000006',
            'payload_hash' => $payloadHash,
            'source_key' => $sourceKey,
            'definition_version' => $query->definitionVersion,
            'query' => $configuration,
            'format' => ReportExportFormat::Xlsx,
            'status' => ReportExportStatus::Pending,
            'disk' => 'local',
            'path' => null,
            'file_name' => 'saldos-de-inventario-demo.xlsx',
            'mime_type' => null,
            'file_size' => null,
            'expires_at' => now()->addDays(30),
            'completed_at' => null,
            'failed_at' => null,
            'failure_code' => null,
            'failure_message' => null,
        ])->save();

        $source = app(ReportSourceRegistry::class)->get($sourceKey);
        $file = app(ReportExportWriter::class)->write($export, $source, $query);
        $export->forceFill([
            ...$file,
            'status' => ReportExportStatus::Completed,
            'completed_at' => now(),
        ])->save();
    }

    /** @return array{product_id: int, stock_location_id: int, on_hand_delta: string, unit: string} */
    private function movementLine(Product $product, StockLocation $location, string $onHand): array
    {
        return [
            'product_id' => $product->getKey(),
            'stock_location_id' => $location->getKey(),
            'on_hand_delta' => $onHand,
            'unit' => $product->base_unit->value,
        ];
    }

    /**
     * @param  list<array{product_id: int, stock_location_id: int, on_hand_delta: string, unit: string}>  $lines
     */
    private function saveMovement(
        string $operationId,
        InventoryMovementType $type,
        ?int $supplierId,
        string $reason,
        Carbon $occurredAt,
        array $lines,
        User $admin,
        ?string $referenceType = null,
        ?string $referenceId = null,
    ): void {
        // Futuro: excluir líneas sanitarias nuevas sin borrar movimientos ni líneas históricas existentes.
        if (! config('inventory.health_stock_enabled')) {
            $healthProductIds = Product::query()->whereIn('kind', [ProductKind::Medicine, ProductKind::Vaccine])->pluck('id')->all();
            $lines = array_values(array_filter($lines, static fn (array $line): bool => ! in_array($line['product_id'], $healthProductIds, true)));
        }
        if ($lines === []) {
            return;
        }

        $movement = InventoryMovement::query()->firstOrNew(['operation_id' => $operationId]);
        $movement->forceFill([
            'operation_id' => $operationId,
            'request_hash' => hash('sha256', 'local-demo|'.$operationId),
            'type' => $type,
            'supplier_id' => $supplierId,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'occurred_at' => $occurredAt,
            'created_by' => $admin->getKey(),
            'created_at' => $occurredAt,
        ])->save();

        foreach ($lines as $definition) {
            $line = InventoryMovementLine::query()->firstOrNew([
                'inventory_movement_id' => $movement->getKey(),
                'product_id' => $definition['product_id'],
                'stock_location_id' => $definition['stock_location_id'],
            ]);
            $line->forceFill([
                'unit' => $definition['unit'],
                'on_hand_delta' => $definition['on_hand_delta'],
            ])->save();
        }
    }
}
