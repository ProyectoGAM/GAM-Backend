<?php

namespace Tests\Feature\Vehicles;

use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Models\Deliveries\Delivery;
use App\Models\User;
use App\Models\Vehicles\Vehicle;
use App\Models\Vehicles\VehicleUsage;
use App\Services\IdentityAndAccess\PinHasher;
use Database\Seeders\IdentityPermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class VehicleEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_active_usage_replay_is_idempotent_but_changed_or_new_requests_cannot_reserve_it_again(): void
    {
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id.'/usos';
        $payload = [
            'purpose' => 'Inspection', 'odometer_km' => '0250.00',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $id = $this->postJson($url, $payload)->assertCreated()->json('data.public_id');
        $this->postJson($url, [...$payload, 'odometer_km' => '250'])
            ->assertCreated()->assertJsonPath('data.public_id', $id);
        $this->postJson($url, [...$payload, 'purpose' => 'Delivery'])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->postJson($url, [...$payload, 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->assertSame($id, VehicleUsage::query()->where('vehicle_id', $vehicle->id)->sole()->public_id);
        $this->assertDatabaseCount('vehicle_meter_readings', 1);
    }

    public function test_retirement_is_blocked_during_active_usage_and_records_one_status_transition(): void
    {
        $actor = $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id;
        $usage = $this->postJson($url.'/usos', [
            'purpose' => 'Inspection', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.public_id');
        $payload = ['status' => 'retired', 'reason' => 'End of service'];

        $this->patchJson($url.'/estado', $payload)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('active', $vehicle->fresh()->status);
        $this->assertDatabaseMissing('vehicle_status_changes', ['vehicle_id' => $vehicle->id, 'to_status' => 'retired']);
        $this->postJson('/api/v1/vehiculos/usos/'.$usage.'/cierre')->assertOk();
        $this->patchJson($url.'/estado', $payload)->assertOk()->assertJsonPath('data.status', 'retired');
        $this->patchJson($url.'/estado', $payload)->assertOk()->assertJsonPath('data.status', 'retired');
        $transition = $vehicle->statusChanges()->where('to_status', 'retired')->sole();
        $this->assertSame('active', $transition->from_status);
        $this->assertSame($actor->id, $transition->actor_id);
        $this->assertSame('End of service', $transition->reason);
    }

    public function test_fleet_index_filters_results_and_lists_eligible_drivers(): void
    {
        $driver = $this->driver();
        $this->administrator();
        $available = Vehicle::factory()->create(['make' => 'Coverage Fleet', 'habitual_driver_id' => $driver->id]);
        Vehicle::factory()->create(['make' => 'Coverage Fleet', 'status' => 'out_of_service']);

        $this->getJson('/api/v1/vehiculos/conductores')->assertOk()
            ->assertJsonFragment(['id' => $driver->id, 'name' => $driver->name]);
        $this->getJson('/api/v1/vehiculos?search=Coverage%20Fleet&status=active&availability=available&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $available->public_id);
        $this->getJson('/api/v1/vehiculos?search=Coverage%20Fleet')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_fuel_replay_normalizes_decimals_and_rejects_changed_payload(): void
    {
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id.'/combustible';
        $payload = ['liters' => '5.500', 'fuel_type' => 'diesel', 'amount' => '100.000', 'idempotency_key' => (string) Str::uuid()];

        $fuel = $this->postJson($url, $payload)->assertCreated()->json('data.id');
        $this->postJson($url, [...$payload, 'liters' => '05.50', 'amount' => '0100'])
            ->assertOk()->assertJsonPath('data.id', $fuel);
        $this->postJson($url, [...$payload, 'liters' => '6'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->postJson($url, [...$payload, 'idempotency_key' => (string) Str::uuid(), 'usage_id' => (string) Str::ulid()])
            ->assertUnprocessable()->assertJsonValidationErrors('usage_id');
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $fuel);
        $this->assertDatabaseCount('vehicle_fuel_entries', 1);
    }

    public function test_fuel_receipt_can_be_downloaded_and_conflicting_replay_leaves_no_extra_file(): void
    {
        Storage::fake('local');
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $other = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id.'/combustible';
        $payload = ['liters' => '5', 'fuel_type' => 'diesel', 'amount' => '100', 'idempotency_key' => (string) Str::uuid()];
        $receipt = static fn () => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n");
        $created = $this->post($url, [...$payload, 'receipt' => $receipt()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.receipt_name', 'receipt.pdf');
        $id = $created->json('data.id');
        $this->post($url, [...$payload, 'receipt' => $receipt()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->post($url, [...$payload, 'amount' => '101', 'receipt' => $receipt()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->get($url.'/'.$id.'/comprobante')->assertDownload('receipt.pdf');
        $this->get('/api/v1/vehiculos/'.$other->public_id.'/combustible/'.$id.'/comprobante')->assertNotFound();
        $this->getJson('/api/v1/vehiculos/'.$vehicle->public_id)->assertOk()
            ->assertJsonFragment(['id' => $id, 'receipt_name' => 'receipt.pdf']);
    }

    public function test_maintenance_completion_reschedules_linked_plan_and_validates_transitions(): void
    {
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id;
        $plans = $url.'/planes-mantenimiento';
        $plan = $this->postJson($plans, ['task' => 'Replace oil', 'interval_days' => 30, 'interval_km' => 500])
            ->assertCreated()->json('data.public_id');
        $this->patchJson($plans.'/'.$plan, ['task' => 'Replace engine oil', 'interval_days' => 30, 'interval_km' => 500])
            ->assertOk()->assertJsonPath('data.task', 'Replace engine oil');
        $payload = [
            'type' => 'preventive', 'description' => 'Planned service', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['plan_id' => $plan]],
        ];
        $created = $this->postJson($url.'/mantenimientos', $payload)->assertCreated();
        $id = $created->json('data.public_id');
        $item = $created->json('data.items.0.public_id');
        $this->postJson($url.'/mantenimientos', $payload)->assertCreated()->assertJsonPath('data.public_id', $id);
        $this->postJson($url.'/mantenimientos', [...$payload, 'description' => 'Other service'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

        $transition = '/api/v1/vehiculos/mantenimientos/'.$id;
        $this->postJson($transition.'/inicio', ['version' => 2])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->postJson($transition.'/inicio', ['version' => 1])->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson($transition.'/inicio')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson($transition.'/finalizacion', ['completed_item_ids' => [(string) Str::ulid()]])
            ->assertUnprocessable()->assertJsonValidationErrors('completed_item_ids');
        $this->postJson($transition.'/finalizacion', ['completed_item_ids' => [$item], 'odometer_km' => 1000])
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.items.0.completed', true);
        $this->postJson($transition.'/finalizacion')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson($transition.'/anulacion', ['reason' => 'Already completed'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson($url.'/mantenimientos')->assertOk()->assertJsonPath('data.data.0.public_id', $id);
        $this->getJson($plans)->assertOk()->assertJsonPath('data.data.0.public_id', $plan);
        $this->getJson($url)->assertOk()->assertJsonFragment(['id' => $plan, 'task' => 'Replace engine oil']);
        $this->assertDatabaseHas('vehicle_maintenance_plans', ['public_id' => $plan, 'next_due_odometer_km' => 1500]);
    }

    public function test_active_usage_blocks_immobilizing_maintenance_until_the_vehicle_is_released(): void
    {
        $driver = $this->driver();
        $admin = $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id;
        $this->patchJson($url, ['plate' => $vehicle->plate, 'make' => 'Fiat', 'model' => 'Fiorino'])
            ->assertOk()->assertJsonPath('data.model', 'Fiorino');
        $usage = $this->postJson($url.'/usos', [
            'driver_id' => $driver->id, 'purpose' => 'Inspection', 'odometer_km' => 250,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.driver_id', $driver->id)->json('data.public_id');
        $this->getJson($url.'/usos')->assertOk()->assertJsonPath('data.data.0.public_id', $usage);
        $this->getJson($url.'/lecturas')->assertOk()->assertJsonPath('data.0.source', 'usage_start');
        $fuel = [
            'usage_id' => $usage, 'liters' => 2, 'fuel_type' => 'diesel', 'amount' => '10',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $fuelId = $this->postJson($url.'/combustible', $fuel)->assertCreated()->json('data.id');
        $this->postJson($url.'/combustible', $fuel)->assertOk()->assertJsonPath('data.id', $fuelId);
        $operator = User::factory()->create();
        $operator->roles()->firstOrFail()->givePermissionTo('can_manage_vehicle_fuel');
        Sanctum::actingAs($operator, ['api:access']);
        $this->postJson($url.'/combustible', [...$fuel, 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('usage_id');
        $this->assertDatabaseCount('vehicle_fuel_entries', 1);
        Sanctum::actingAs($admin, ['api:access']);

        $maintenance = $this->postJson($url.'/mantenimientos', [
            'type' => 'corrective', 'description' => 'Inspection repair', 'immobilizes_vehicle' => true,
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.public_id');
        $start = '/api/v1/vehiculos/mantenimientos/'.$maintenance.'/inicio';
        $this->postJson($start)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson('/api/v1/vehiculos/usos/'.$usage.'/cierre', ['odometer_km' => 260])->assertOk();
        $this->postJson($start)->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->patchJson($url.'/estado', ['status' => 'out_of_service', 'reason' => 'Inspection'])
            ->assertOk()->assertJsonPath('data.status', 'out_of_service');
    }

    public function test_private_maintenance_document_belongs_to_its_vehicle(): void
    {
        Storage::fake('local');
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $other = Vehicle::factory()->create();
        $base = '/api/v1/vehiculos/'.$vehicle->public_id.'/mantenimientos';
        $maintenance = $this->postJson($base, [
            'type' => 'corrective', 'description' => 'Service', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.public_id');
        $peer = '/api/v1/vehiculos/'.$other->public_id.'/mantenimientos/'.$maintenance.'/documentos';
        $path = $base.'/'.$maintenance.'/documentos';
        $file = static fn () => [
            'title' => 'Workshop invoice', 'document_type' => 'invoice',
            'file' => UploadedFile::fake()->createWithContent('maintenance.pdf', "%PDF-1.4\n"),
        ];
        $this->post($peer, $file(), ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());
        $id = $this->post($path, $file(), ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.original_name', 'maintenance.pdf')->json('data.id');
        $this->get($path.'/'.$id)->assertDownload('maintenance.pdf');
        $this->get($peer.'/'.$id)->assertNotFound();
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $documents = '/api/v1/vehiculos/'.$vehicle->public_id.'/documentos';
        $registration = $this->post($documents, $file(), ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $this->get($documents.'/'.$registration)->assertDownload('maintenance.pdf');
        $this->get('/api/v1/vehiculos/'.$other->public_id.'/documentos/'.$registration)->assertNotFound();
        $this->assertCount(2, Storage::disk('local')->allFiles());

        $this->mock(AuditRecorder::class)->shouldReceive('record')->once()
            ->andThrow(new \RuntimeException('Audit unavailable'));
        $this->post($path, $file(), ['Accept' => 'application/json'])->assertInternalServerError();
        $this->assertDatabaseCount('vehicle_maintenance_documents', 1);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_failed_private_storage_write_does_not_create_document_or_fuel_records(): void
    {
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $url = '/api/v1/vehiculos/'.$vehicle->public_id;
        $maintenance = $this->postJson($url.'/mantenimientos', [
            'type' => 'corrective', 'description' => 'Service', 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.public_id');
        $disk = $this->mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->twice()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $pdf = static fn () => UploadedFile::fake()->createWithContent('receipt.pdf', "%PDF-1.4\n");
        $this->post($url.'/combustible', [
            'liters' => 5, 'fuel_type' => 'diesel', 'amount' => '100',
            'idempotency_key' => (string) Str::uuid(), 'receipt' => $pdf(),
        ], ['Accept' => 'application/json'])->assertInternalServerError();
        $this->post($url.'/mantenimientos/'.$maintenance.'/documentos', [
            'title' => 'Invoice', 'document_type' => 'invoice', 'file' => $pdf(),
        ], ['Accept' => 'application/json'])->assertInternalServerError();
        $this->assertDatabaseCount('vehicle_fuel_entries', 0);
        $this->assertDatabaseCount('vehicle_maintenance_documents', 0);
    }

    /** @comment Preparación: crea una cuenta administrativa con permisos del catálogo de flota. */
    private function administrator(): User
    {
        $this->seed(IdentityPermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->syncRoles(['admin']);
        Sanctum::actingAs($admin, ['api:access']);

        return $admin;
    }

    /** @comment Preparación: registra un repartidor con permisos de salida y PIN de prueba. */
    private function driver(): User
    {
        $this->seed(IdentityPermissionSeeder::class);
        config(['identity.pin.pepper' => 'vehicle-test-pepper']);
        $driver = User::factory()->create(['operation_pin_hash' => app(PinHasher::class)->hash('0007')]);
        $driver->syncRoles(['delivery']);
        Sanctum::actingAs($driver, ['api:access']);

        return $driver;
    }

    /** Alta, matrícula normalizada y exclusión de vehículos no operativos del selector. */
    public function test_admin_can_create_vehicle_and_driver_sees_only_available_vehicles(): void
    {
        // Preparación: crea la flota y prepara la sesión del administrador.
        $this->administrator();

        // Acción: registra una ficha con matrícula que contiene separadores.
        $vehicle = $this->postJson('/api/v1/vehiculos', ['plate' => 'ab-123 cd', 'make' => 'Fiat', 'model' => 'Fiorino', 'capacity_kg' => '600.00'])
            ->assertCreated()->assertJsonPath('data.plate', 'AB-123 CD')->assertJsonPath('data.status', 'active')->json('data.id');
        $this->assertDatabaseHas('vehicles', ['public_id' => $vehicle, 'plate_normalized' => 'AB123CD']);
        // Comprobación: el historial inicial conserva el estado asignado por defecto.
        $this->assertDatabaseHas('vehicle_status_changes', [
            'vehicle_id' => Vehicle::query()->where('public_id', $vehicle)->sole()->getKey(),
            'from_status' => null,
            'to_status' => 'active',
        ]);

        // Preparación: agrega una unidad fuera de servicio que no debe entrar al selector.
        $unavailable = Vehicle::factory()->create(['status' => 'out_of_service', 'status_reason' => 'Reparación']);

        // Consulta: el repartidor sólo recibe el vehículo habilitado para iniciar.
        $this->driver();
        $this->getJson('/api/v1/vehiculos/disponibles')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $vehicle);
        $this->assertNotSame($vehicle, $unavailable->public_id);
    }

    /** Lecturas manuales idempotentes y orden cronológico del contador. */
    public function test_manual_meter_reading_is_idempotent_and_rejects_a_lower_reading(): void
    {
        // Preparación: crea vehículo y administrador con permiso de registrar lecturas.
        $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $firstKey = (string) Str::uuid();

        // Acción: registra y repite la misma lectura con una clave estable.
        $payload = ['meter_type' => 'odometer', 'value' => '1200.0', 'recorded_at' => '2026-10-20T10:00:00-03:00'];
        $this->postJson('/api/v1/vehiculos/'.$vehicle->public_id.'/lecturas', $payload, ['Idempotency-Key' => $firstKey])->assertCreated();
        $this->postJson('/api/v1/vehiculos/'.$vehicle->public_id.'/lecturas', $payload, ['Idempotency-Key' => $firstKey])->assertCreated();
        $this->assertDatabaseCount('vehicle_meter_readings', 1);

        // Validación: no permite ingresar una lectura más reciente menor al contador previo.
        $this->postJson('/api/v1/vehiculos/'.$vehicle->public_id.'/lecturas', ['meter_type' => 'odometer', 'value' => '1199.0', 'recorded_at' => '2026-10-21T10:00:00-03:00'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('value');
    }

    /** Advertencias de service no bloquean; uso inmovilizante y estado fuera de servicio sí. */
    public function test_due_service_warns_but_immobilization_and_out_of_service_block_selection(): void
    {
        // Preparación: registra un vehículo con un service vencido por fecha.
        $admin = $this->administrator();
        $vehicle = Vehicle::factory()->create();
        $this->postJson('/api/v1/vehiculos/'.$vehicle->public_id.'/planes-mantenimiento', [
            'task' => 'Cambio de aceite', 'interval_days' => 180, 'next_due_at' => now()->subDay()->toDateString(),
        ])->assertCreated();

        // Comprobación: la advertencia informativa no bloquea una nueva salida.
        $driver = $this->driver();
        $this->getJson('/api/v1/vehiculos/disponibles')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.warnings.0', 'Mantenimiento vencido: Cambio de aceite');

        // Acción: programa e inicia mantenimiento inmovilizante luego de cerrar cualquier uso.
        Sanctum::actingAs($admin, ['api:access']);
        $maintenance = $this->postJson('/api/v1/vehiculos/'.$vehicle->public_id.'/mantenimientos', [
            'type' => 'corrective', 'description' => 'Reparación de frenos', 'immobilizes_vehicle' => true, 'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.public_id');
        $this->postJson('/api/v1/vehiculos/mantenimientos/'.$maintenance.'/inicio')->assertOk();

        // Consulta: el repartidor no puede elegir un vehículo inmovilizado por intervención.
        Sanctum::actingAs($driver, ['api:access']);
        $this->getJson('/api/v1/vehiculos/disponibles')->assertOk()->assertJsonCount(0, 'data');
    }

    /** Reparto enlaza el uso y sus lecturas; el cierre libera el vehículo sin kilometraje obligatorio. */
    public function test_delivery_reserves_and_releases_vehicle_with_optional_readings(): void
    {
        // Preparación: configura repartidor, unidad productiva y vehículo.
        $this->driver();
        $vehicle = Vehicle::factory()->create();

        // Acción: inicia un reparto sin carga ni lectura de salida.
        $deliveryId = $this->postJson('/api/v1/repartos', ['pin' => '0007', 'vehicle_id' => $vehicle->public_id, 'start_without_load' => true], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.vehicle.plate', $vehicle->plate)->json('data.id');
        $this->getJson('/api/v1/vehiculos/disponibles')->assertOk()->assertJsonCount(0, 'data');

        // Acción: cierra el reparto con stock cero y sin capturar lectura de cierre.
        $this->postJson('/api/v1/repartos/'.$deliveryId.'/cierre', ['pin' => '0007', 'returned_quantity' => 0], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.vehicle_usage.end_odometer_km', null)->assertJsonMissingPath('data.vehicle_usage.end_engine_hours');

        // Consulta: el uso queda cerrado y el vehículo vuelve a estar disponible.
        $delivery = Delivery::query()->where('public_id', $deliveryId)->firstOrFail();
        $usage = VehicleUsage::query()->where('delivery_id', $delivery->id)->firstOrFail();
        $this->assertSame($vehicle->id, $usage->vehicle_id);
        $this->assertNotNull($usage->ended_at);
        $this->assertNull($usage->active_vehicle_key);
        $this->getJson('/api/v1/vehiculos/disponibles')->assertOk()->assertJsonCount(1, 'data');
    }

    // Flujo: registrar combustible propio no habilita cargas sin uso activo al retirar inicio de repartos.
    public function test_delivery_fuel_permission_requires_usage_even_without_delivery_start_permission(): void
    {
        // Preparación: configura un rol personalizado con combustible propio y sin inicio de repartos.
        $this->seed(IdentityPermissionSeeder::class);
        $actor = User::factory()->create();
        $actor->roles()->firstOrFail()->syncPermissions(['can_view_own_deliveries', 'can_record_delivery_fuel']);
        $vehicle = Vehicle::factory()->create();
        Sanctum::actingAs($actor);

        // Request: exige asociar el combustible al uso propio en lugar de ampliar el alcance del rol.
        $this->postJson('/api/v1/vehiculos/'.$vehicle->public_id.'/combustible', [
            'liters' => '5.000', 'fuel_type' => 'diesel', 'amount' => '100.000',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('usage_id');
        $this->assertDatabaseCount('vehicle_fuel_entries', 0);
    }
}
