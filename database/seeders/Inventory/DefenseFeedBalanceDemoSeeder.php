<?php

namespace Database\Seeders\Inventory;

use App\Actions\Inventory\AdjustFeedBalanceAction;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\Inventory\FeedRecipe;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DefenseFeedBalanceDemoSeeder extends Seeder
{
    public function run(AdjustFeedBalanceAction $adjust): void
    {
        if (! app()->environment('local') && ! (app()->environment('production') && config('app.demo_db_reset_enabled'))) {
            return;
        }

        $actor = User::query()->where('email', config('auth.admin.email'))->sole();

        DB::transaction(function () use ($adjust, $actor): void {
            $initialRecipe = FeedRecipe::query()
                ->where('created_by', $actor->id)
                ->where('idempotency_key', '01a133e2-061b-4a40-820a-93a472c6dc60')
                ->sole();
            foreach ([
                ['unit' => 'Granja El Ombú', 'coverage_key' => 'b7856cd1-1772-46c0-a5a1-2fff8ed01ece', 'grams' => [240000, 360000], 'keys' => ['923442b6-0369-4bc5-b4ce-91d742266e41', '2de0828e-4a1b-40e8-9884-f35020df2556']],
                ['unit' => 'Granja Santa Clara', 'coverage_key' => 'd8e80b19-9986-4f34-a25c-cf4dd2428106', 'grams' => [180000, 300000], 'keys' => ['e5456034-2dcc-4a38-a0e5-c12165817677', '1dd931b2-7a94-4119-aff2-df1736d474a5']],
            ] as $definition) {
                $unit = ProductionUnit::query()->where('normalized_name', Str::lower($definition['unit']))->sole();
                $adjust->execute((int) $initialRecipe->id, (int) $unit->id, 'sumar', 1500000,
                    'Reserva de cobertura ficticia para la defensa.', $definition['coverage_key'], $actor, 'seeder');
                foreach (['6e5dffcd-5f35-49db-a431-c71c59d9230c', '25e2ed88-56cf-4d6f-a9a7-79a3b8f56b04'] as $index => $recipeKey) {
                    $recipe = FeedRecipe::query()->where('created_by', $actor->id)->where('idempotency_key', $recipeKey)->sole();
                    $adjust->execute((int) $recipe->id, (int) $unit->id, 'sumar', $definition['grams'][$index],
                        'Existencia inicial ficticia de ración ya elaborada para la defensa.',
                        $definition['keys'][$index], $actor, 'seeder');
                }
            }
        });
    }
}
