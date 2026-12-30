<?php

namespace Tests\Feature\Deliveries;

use App\Actions\CustomersAndAccounts\RecordCustomerPaymentAction;
use App\Actions\Deliveries\AutomaticallyCloseDeliveryAction;
use App\Actions\Deliveries\ReconcileDeliveryAction;
use App\Actions\Deliveries\RecordDeliveryStopAction;
use App\Actions\Deliveries\ReviewLateDeliveryOperationAction;
use App\Exceptions\Deliveries\DeliveryConflict;
use App\Models\CustomersAndAccounts\Customer;
use App\Models\Deliveries\Delivery;
use App\Models\Deliveries\DeliveryStop;
use App\Models\IdentityAndAccess\Role;
use App\Models\Notifications\OperationalAlert;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class AutomaticDeliveryClosureConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->migrateIsolatedDatabase();
    }

    /** Ejecuta una venta y dos cierres en procesos y conexiones PostgreSQL diferentes. */
    public function test_concurrent_sale_and_duplicate_jobs_serialize_on_delivery(): void
    {
        // Prepara datos confirmados para que los tres procesos puedan leerlos.
        $driver = User::factory()->create();
        $driver->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_update_own_deliveries', 'web'));
        $driverId = $driver->id;
        $delivery = Delivery::factory()->create(['driver_id' => $driverId, 'started_at' => '2026-12-27T23:00:00-03:00']);
        $deliveryId = $delivery->id;
        $delivery->loads()->create([
            'production_unit_id' => $delivery->production_unit_id, 'quantity' => $delivery->loaded_quantity,
            'idempotency_key' => (string) Str::uuid(), 'created_by' => $driverId, 'occurred_at' => $delivery->started_at,
        ]);
        $customer = Customer::factory()->withAccount()->create();
        $customerReference = $customer->public_id;
        $key = (string) Str::uuid();
        $database = DB::connection()->getDatabaseName();

        // Corren el mismo cierre dos veces y envían una venta con el formato normal del módulo.
        $close = static function () use ($deliveryId, $database): void {
            if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== $database) {
                throw new \RuntimeException('Se requiere la misma base PostgreSQL aislada de la prueba.');
            }
            app(AutomaticallyCloseDeliveryAction::class)->execute($deliveryId, CarbonImmutable::parse('2026-12-28T00:00:00-03:00'));
        };
        $sell = static function () use ($deliveryId, $driverId, $customerReference, $key, $database): bool {
            if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== $database) {
                throw new \RuntimeException('Se requiere la misma base PostgreSQL aislada de la prueba.');
            }

            return app(RecordDeliveryStopAction::class)->execute(Delivery::findOrFail($deliveryId), User::findOrFail($driverId), [
                'client_reference' => $customerReference, 'status' => 'delivered', 'client_event_id' => $key,
                'accounting_version' => 2, 'payment' => ['amount' => '0.000'], 'occurred_at' => '2026-12-27T23:58:00-03:00',
                'items' => [['unit' => 'huevo', 'eggs_per_unit' => 1, 'amount' => '10', 'unit_price' => 3]],
            ], $key) instanceof DeliveryStop;
        };
        [$sold, $replayed] = $this->concurrent([$sell, $sell, $close, $close]);

        // Verifica la instantánea que corresponde al orden real y un único episodio y cierre.
        $delivery->refresh();
        $this->assertSame($sold, $replayed);
        $this->assertSame('completed', $delivery->status->value);
        $this->assertSame($sold ? 90 : 100, $delivery->automatic_close['saldo_teorico']);
        $this->assertSame($sold ? '30.000' : '0.000', $delivery->financial_snapshot['merchandise_amount']);
        $this->assertDatabaseCount('customer_account_movements', $sold ? 1 : 0);
        $this->assertDatabaseCount('delivery_operation_reviews', $sold ? 0 : 1);
        $this->assertDatabaseCount('egg_stock_transactions', 0);
        $this->assertDatabaseCount('operational_alerts', 1);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'delivery_automatically_closed')->count());
    }

    /** Dos administradores y la conciliación compiten por el mismo reparto. */
    public function test_concurrent_approvals_post_once_and_serialize_with_reconciliation(): void
    {
        // Prepara actores independientes y un cobro tardío confirmado únicamente como pendiente.
        $driver = User::factory()->create();
        $driver->roles()->firstOrFail()->givePermissionTo(Permission::findOrCreate('can_update_own_deliveries', 'web'));
        $role = Role::findOrCreate('admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('can_view_delivery_history', 'web'));
        $admins = User::factory()->count(3)->create();
        foreach ($admins as $admin) {
            $admin->syncRoles([$role]);
        }
        $delivery = Delivery::factory()->create(['driver_id' => $driver->id, 'loaded_quantity' => 0,
            'started_at' => '2026-12-27T23:00:00-03:00']);
        $deliveryId = $delivery->id;
        app(AutomaticallyCloseDeliveryAction::class)->execute($deliveryId, CarbonImmutable::parse('2026-12-28T00:00:00-03:00'));
        $key = Str::uuid()->toString();
        $customer = Customer::factory()->withAccount()->create();
        app(RecordCustomerPaymentAction::class)->execute($customer, $driver, [
            'amount' => '12.500', 'payment_method' => 'cash', 'client_event_id' => $key, 'occurred_at' => '2026-12-27T23:58:00-03:00',
        ], $key, $delivery);
        $reviewId = $delivery->operationReviews()->firstOrFail()->public_id;
        $database = DB::connection()->getDatabaseName();

        // Lanza dos decisiones con claves distintas y un intento de conciliación en tres conexiones.
        $decisions = [];
        foreach ($admins->take(2)->pluck('id') as $adminId) {
            $decisions[] = static function () use ($deliveryId, $reviewId, $adminId, $database): bool {
                if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== $database) {
                    throw new \RuntimeException('Se requiere la misma base PostgreSQL aislada de la prueba.');
                }
                try {
                    app(ReviewLateDeliveryOperationAction::class)->execute(Delivery::findOrFail($deliveryId), $reviewId,
                        User::findOrFail($adminId), Str::uuid()->toString(), true, null);

                    return true;
                } catch (DeliveryConflict) {
                    return false;
                }
            };
        }
        $reconcilerId = $admins->last()->id;
        $reconcile = static function () use ($deliveryId, $reconcilerId, $database): bool {
            if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== $database) {
                throw new \RuntimeException('Se requiere la misma base PostgreSQL aislada de la prueba.');
            }
            try {
                app(ReconcileDeliveryAction::class)->execute(Delivery::findOrFail($deliveryId), User::findOrFail($reconcilerId),
                    ['returned_quantity' => 0], Str::uuid()->toString());

                return true;
            } catch (DeliveryConflict) {
                return false;
            }
        };
        [$first, $second, $reconciled] = $this->concurrent([...$decisions, $reconcile]);

        // Consulta el pago único y verifica que la alerta solo se resuelva si la conciliación alcanzó a confirmar.
        $this->assertNotSame($first, $second);
        $this->assertDatabaseCount('customer_account_movements', 1);
        $this->assertDatabaseHas('customer_account_movements', ['amount' => '-12.500']);
        $this->assertDatabaseCount('egg_stock_transactions', 0);
        $this->assertSame($reconciled, OperationalAlert::query()->firstOrFail()->resolved_at !== null);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'delivery_offline_operation_approved')->count());
    }

    /** @param list<\Closure> $tasks @return list<mixed> */
    private function concurrent(array $tasks): array
    {
        $appEnvironment = getenv('APP_ENV');
        $dbEnvironment = getenv('DB_DATABASE');
        putenv('APP_ENV=testing');
        putenv('DB_DATABASE='.DB::connection()->getDatabaseName());
        try {
            return Concurrency::driver('process')->run($tasks, timeout: 30);
        } finally {
            putenv($appEnvironment === false ? 'APP_ENV' : 'APP_ENV='.$appEnvironment);
            putenv($dbEnvironment === false ? 'DB_DATABASE' : 'DB_DATABASE='.$dbEnvironment);
        }
    }
}
