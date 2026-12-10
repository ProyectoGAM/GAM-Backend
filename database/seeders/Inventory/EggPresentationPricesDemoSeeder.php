<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\EggPresentation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class EggPresentationPricesDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') && ! (app()->environment('production') && config('app.demo_db_reset_enabled'))) {
            return;
        }

        // Keep catalog defaults consistent with the demo deliveries' price of 10 UYU per egg.
        DB::transaction(function (): void {
            foreach (['huevo' => 1, 'maple' => 30, 'cajon_6' => 180, 'cajon_12' => 360, 'caja' => 360] as $code => $eggs) {
                EggPresentation::query()
                    ->where('code', $code)
                    ->where('eggs_per_unit', $eggs)
                    ->whereNull('default_unit_price')
                    ->update(['default_unit_price' => $eggs * 10]);
            }
        });
    }
}
