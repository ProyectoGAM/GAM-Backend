<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory\EggPresentation;
use Database\Seeders\Inventory\EggPresentationPricesDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EggPresentationPricesDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeding_sets_missing_base_prices_without_overwriting_edits(): void
    {
        $this->app->instance('env', 'local');

        $this->seed(EggPresentationPricesDemoSeeder::class);

        foreach (['huevo' => 10, 'maple' => 300, 'cajon_6' => 1800, 'cajon_12' => 3600, 'caja' => 3600] as $code => $price) {
            $this->assertDatabaseHas('egg_presentations', ['code' => $code, 'default_unit_price' => $price]);
        }

        EggPresentation::query()->where('code', 'maple')->update(['default_unit_price' => 275]);
        $this->seed(EggPresentationPricesDemoSeeder::class);

        $this->assertDatabaseCount('egg_presentations', 5);
        $this->assertDatabaseHas('egg_presentations', ['code' => 'maple', 'default_unit_price' => 275]);
    }

    public function test_production_without_demo_mode_keeps_catalog_prices_unset(): void
    {
        $this->app->instance('env', 'production');
        config(['app.demo_db_reset_enabled' => false]);

        $this->app->call([new EggPresentationPricesDemoSeeder, 'run']);

        $this->assertSame(0, EggPresentation::query()->whereNotNull('default_unit_price')->count());
    }
}
