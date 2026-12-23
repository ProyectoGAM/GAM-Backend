<?php

namespace Tests\Feature\Inventory;

use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Models\AuditAndTraceability\AuditEntry;
use App\Models\Deliveries\Delivery;
use App\Models\IdentityAndAccess\Role;
use App\Models\Inventory\EggPresentationPrice;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class EggPriceEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ROOT = '/api/v1/inventario/';

    private const MAPLE = self::ROOT.'presentaciones-huevos/maple';

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $user->syncRoles([Role::findOrCreate('admin', 'web')]);
        Sanctum::actingAs($user, ['api:access']);
    }

    private function createOption(string $catalog, string $name): int
    {
        return $this->postJson(self::ROOT.$catalog.'-huevos', ['name' => $name])->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
    }

    public function test_only_create_is_allowed_during_active_delivery_and_retries_never_replace(): void
    {
        $type = $this->createOption('tipos', 'Especial');
        $color = $this->createOption('colores', 'Blanco');
        $other = $this->createOption('colores', 'Colorado');
        $root = self::ROOT.'presentaciones-huevos';
        $url = self::MAPLE."/precios/$type/$color";
        $this->getJson($root)->assertOk()->assertJsonPath('meta.locked', false)
            ->assertJsonPath('meta.can_create_specific_price', true);

        $delivery = Delivery::factory()->create();
        $this->getJson($root)->assertOk()->assertJsonPath('meta.locked', true)
            ->assertJsonPath('meta.can_create_specific_price', true);
        $this->putJson($url, ['unit_price' => 100])->assertConflict();
        $this->postJson($url, ['unit_price' => 330])->assertCreated()
            ->assertJsonPath('data.unit_price', 330)->assertJsonPath('data.egg_type_id', $type)
            ->assertJsonPath('data.egg_color_id', $color);
        $this->postJson($url, ['unit_price' => 330])->assertConflict();
        $this->postJson($url, ['unit_price' => 999])->assertConflict();
        $this->putJson($url, ['unit_price' => 999])->assertConflict();
        $this->deleteJson($url)->assertConflict();
        $this->postJson($root, ['name' => 'Caja', 'eggs_per_unit' => 12, 'default_unit_price' => 100])->assertConflict();
        $this->patchJson(self::MAPLE, ['default_unit_price' => 100])->assertConflict();
        $this->deleteJson(self::MAPLE)->assertConflict();
        foreach (['tipos-huevos' => $type, 'colores-huevos' => $color] as $path => $id) {
            $this->postJson(self::ROOT.$path, ['name' => 'Otra opción'])->assertConflict();
            $this->patchJson(self::ROOT.$path.'/'.$id, ['is_active' => false])->assertConflict();
        }
        $delivery->forceFill(['status' => 'completed', 'closed_at' => now()])->save();
        $this->postJson($url, ['unit_price' => 999])->assertConflict();
        $this->assertDatabaseHas('egg_presentation_prices', ['unit_price' => 330]);
        $this->assertSame(1, AuditEntry::query()->where('event', 'egg_presentation_price_created')->count());
        $this->assertSame(0, AuditEntry::query()->where('event', 'egg_presentation_price_updated')->count());
        $this->postJson(self::MAPLE."/precios/$type/$other", ['unit_price' => 0])->assertCreated();
        $this->putJson($url, ['unit_price' => 300])->assertOk()->assertJsonPath('data.unit_price', 300);
        $this->deleteJson($url)->assertNoContent();
    }

    public function test_create_only_checks_permissions_live_options_and_audit_rollback(): void
    {
        $type = $this->createOption('tipos', '1');
        $color = $this->createOption('colores', 'Blanco');
        $other = $this->createOption('colores', 'Inactivo');
        $this->patchJson(self::ROOT."colores-huevos/$other", ['is_active' => false])->assertOk();
        $this->deleteJson(self::ROOT.'presentaciones-huevos/huevo')->assertNoContent();
        Delivery::factory()->create();
        $url = self::MAPLE."/precios/$type/$color";
        $this->postJson(self::MAPLE."/precios/$type/$other", ['unit_price' => 1])->assertConflict();
        $this->postJson(self::ROOT."presentaciones-huevos/huevo/precios/$type/$color", ['unit_price' => 1])->assertNotFound();
        foreach ([null, -1, 1.5, 2147483648] as $invalid) {
            $this->postJson($url, ['unit_price' => $invalid])->assertUnprocessable();
        }
        $this->mock(AuditRecorder::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Auditoría'));
        $this->postJson($url, ['unit_price' => 1])->assertInternalServerError();
        Sanctum::actingAs(User::factory()->create(), ['api:access']);
        $this->postJson($url, ['unit_price' => 1])->assertForbidden();
        $this->assertDatabaseCount('egg_presentation_prices', 0);
    }

    public function test_only_exact_prices_are_stored_and_base_changes_preserve_them(): void
    {
        foreach (['egg_types', 'egg_colors', 'egg_presentation_prices'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $t = $this->createOption('tipos', '0');
        $other = $this->createOption('tipos', 'Especial');
        $c = $this->createOption('colores', 'Blanco');
        $red = $this->createOption('colores', 'Colorado');
        $query = "/precio?egg_type_id=$t&egg_color_id=$c";
        $url = self::MAPLE."/precios/$t/$c";
        $this->getJson(self::MAPLE.$query)->assertOk()->assertJsonPath('data.price_source', 'unconfigured')->assertJsonPath('data.unit_price', null);
        $this->patchJson(self::MAPLE, ['default_unit_price' => 300])->assertOk();
        $this->getJson(self::MAPLE.$query)->assertJsonPath('data.unit_price', 300);
        $this->assertDatabaseCount('egg_presentation_prices', 0);
        foreach ([330, 330] as $price) {
            $this->putJson($url, ['unit_price' => $price])->assertSuccessful();
        }
        $this->assertDatabaseCount('egg_presentation_prices', 1);
        $this->assertSame(1, AuditEntry::query()->where('event', 'egg_presentation_price_created')->count());
        $this->getJson(self::MAPLE.'/precios')->assertOk()->assertJsonCount(1, 'data');
        foreach ([[$t, $red], [$other, $c], [$other, $red]] as [$type,$color]) {
            $this->getJson(self::MAPLE."/precio?egg_type_id=$type&egg_color_id=$color")->assertJsonPath('data.price_source', 'base')->assertJsonPath('data.unit_price', 300);
        }
        $this->getJson(self::ROOT.'presentaciones-huevos/huevo'.$query)->assertJsonPath('data.unit_price', null);
        $this->patchJson(self::MAPLE, ['default_unit_price' => 350])->assertOk()->assertJsonPath('data.default_unit_price', 350);
        $this->getJson(self::MAPLE.$query)->assertJsonPath('data.unit_price', 330)->assertJsonPath('data.price_source', 'specific');
        $this->putJson($url, ['unit_price' => 0])->assertOk();
        $this->getJson(self::MAPLE.$query)->assertJsonPath('data.unit_price', 0);
        $this->deleteJson($url)->assertNoContent();
        $this->getJson(self::MAPLE.$query)->assertJsonPath('data.unit_price', 350);
        $this->assertDatabaseCount('egg_presentation_prices', 0);
    }

    public function test_inactive_options_keep_prices_and_active_deliveries_lock_writes(): void
    {
        $t = $this->createOption('tipos', '1');
        $c = $this->createOption('colores', 'Blanco');
        $url = self::MAPLE."/precios/$t/$c";
        $query = self::MAPLE."/precio?egg_type_id=$t&egg_color_id=$c";
        $this->putJson($url, ['unit_price' => 100])->assertCreated();
        foreach (["tipos-huevos/$t", "colores-huevos/$c"] as $path) {
            $this->patchJson(self::ROOT.$path, ['is_active' => false])->assertOk();
            $this->getJson($query)->assertConflict();
            $this->putJson($url, ['unit_price' => 150])->assertConflict();
            $this->patchJson(self::ROOT.$path, ['is_active' => true])->assertOk();
            $this->getJson($query)->assertJsonPath('data.unit_price', 100);
        }
        Delivery::factory()->create();
        $this->deleteJson($url)->assertConflict();
        $this->putJson($url, ['unit_price' => 150])->assertConflict();
        $this->patchJson(self::ROOT."tipos-huevos/$t", ['name' => 'Nuevo'])->assertConflict();
        $this->getJson($query)->assertOk();
    }

    public function test_validation_and_access(): void
    {
        $t = $this->createOption('tipos', 'Grande');
        $c = $this->createOption('colores', 'Blanco');
        $url = self::MAPLE."/precios/$t/$c";
        $this->postJson(self::ROOT.'tipos-huevos', ['name' => ' grande '])->assertUnprocessable();
        $this->getJson(self::MAPLE."/precio?egg_type_id=$t")->assertUnprocessable();
        foreach ([null, -1, 1.5, 2147483648] as $price) {
            $this->putJson($url, ['unit_price' => $price])->assertUnprocessable();
        }
        $this->putJson($url, ['unit_price' => 1, 'extra' => true])->assertUnprocessable();
        $this->putJson(self::MAPLE."/precios/$t/99999", ['unit_price' => 1])->assertNotFound();
        Sanctum::actingAs(User::factory()->create(), ['api:access']);
        $this->getJson(self::ROOT.'colores-huevos')->assertForbidden();
        $this->putJson($url, ['unit_price' => 1])->assertForbidden();
    }

    public function test_renaming_options_keeps_prices_and_deleted_presentations_hide_them(): void
    {
        $type = $this->createOption('tipos', 'Grande');
        $color = $this->createOption('colores', 'Azul');
        $url = self::MAPLE."/precios/$type/$color";
        $this->putJson($url, ['unit_price' => 2147483647])->assertCreated();
        $this->patchJson(self::ROOT."tipos-huevos/$type", ['name' => 'Mediano'])->assertOk();
        $this->getJson(self::ROOT.'tipos-huevos')->assertJsonPath('data.0.name', 'Mediano');
        $this->getJson(self::MAPLE.'/precios')->assertJsonPath('data.0.unit_price', 2147483647);
        $this->deleteJson(self::MAPLE)->assertNoContent();
        $this->getJson(self::MAPLE.'/precios')->assertNotFound();
        $this->putJson($url, ['unit_price' => 5])->assertNotFound();
        $this->assertDatabaseCount('egg_presentation_prices', 1);
    }

    public function test_database_rejects_duplicate_combinations(): void
    {
        $price = EggPresentationPrice::factory()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        $price->replicate()->save();
    }

    public function test_audit_failure_rolls_back_catalog_write(): void
    {
        $this->mock(AuditRecorder::class)->shouldReceive('record')->once()->andThrow(new \RuntimeException('Auditoría'));
        $this->postJson(self::ROOT.'tipos-huevos', ['name' => 'Nuevo'])->assertInternalServerError();
        $this->assertDatabaseCount('egg_types', 0);
    }
}
