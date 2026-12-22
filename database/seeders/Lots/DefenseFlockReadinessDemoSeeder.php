<?php

namespace Database\Seeders\Lots;

use App\Actions\Lots\RecordEggCollectionAction;
use App\Actions\ManagementPlans\RecordManualPracticeAction;
use App\Enums\Lots\FlockStatus;
use App\Enums\ManagementPlans\ScheduledActivityType;
use App\Enums\Notifications\AlertTimingType;
use App\Interfaces\Clock;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\Lots\EggCollection;
use App\Models\Lots\Flock;
use App\Models\Lots\FlockOperation;
use App\Models\ManagementPlans\FlockPlanActivity;
use App\Models\User;
use App\Services\ManagementPlans\ScheduledPlanActivities;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DefenseFlockReadinessDemoSeeder extends Seeder
{
    // Match the previous week's daily totals: El Ombu 188; Santa Clara 177 including the correction example.
    // The two feeding demo lots intentionally retain their missing-collection alerts.
    private const COLLECTIONS = [
        'DEMO-LOT-A' => 23,
        'DEMO-LOT-B' => 16,
        'DEMO-LOT-D' => 6,
        'DEMO-LOT-E' => 13,
        'LOT-EGG-TEST' => 87,
        'LOT-PESAJE-TEST' => 43,
        'DEMO-EGG-SANTA-CLARA-HIST' => 127,
    ];

    public function run(RecordEggCollectionAction $collect, RecordManualPracticeAction $practice, ScheduledPlanActivities $activities, Clock $clock): void
    {
        if (! app()->environment('local') && ! (app()->environment('production') && config('app.demo_db_reset_enabled'))) {
            return;
        }

        DB::transaction(function () use ($collect, $practice, $activities, $clock): void {
            $actor = User::query()->where('email', config('auth.admin.email'))->lockForUpdate()->sole();
            $now = $clock->now()->setTimezone((string) config('lots.timezone'));
            $flocks = Flock::query()->whereIn('code', array_keys(self::COLLECTIONS))
                ->whereIn('status', [FlockStatus::Active, FlockStatus::Quarantined])
                ->where('current_quantity', '>', 0)->get()->keyBy('public_id');

            foreach ($flocks as $flock) {
                $key = $this->key('egg:'.$flock->code);
                if (FlockOperation::query()->where('created_by', $actor->id)->where('idempotency_key', $key)->exists()
                    || EggCollection::query()->where('flock_id', $flock->id)->where('status', 'recorded')
                        ->whereBetween('occurred_at', [$now->startOfDay()->toIso8601String(), $now->toIso8601String()])->exists()) {
                    continue;
                }

                $collect->execute($flock, [
                    'quantity' => self::COLLECTIONS[$flock->code],
                    'occurred_at' => $now->toIso8601String(),
                    'notes' => 'Recoleccion ficticia del dia de la demostracion.',
                    'idempotency_key' => $key,
                ], $actor, 'seeder');
            }

            foreach (ProductionUnit::query()->whereKey($flocks->pluck('production_unit_id')->unique())->get() as $unit) {
                $through = $now->startOfDay()->subDays(AlertTimingType::ManualPracticeDue->thresholds($unit)->firstDay());
                foreach ($activities->pending(ScheduledActivityType::ManualPractice, $unit->id, $now, $through) as $key => $item) {
                    $flock = $flocks->get($item['flock_id']);
                    if ($flock === null) {
                        continue;
                    }

                    $activity = FlockPlanActivity::query()->where('public_id', $item['entity_id'])->firstOrFail();
                    if ($activity->practice_type !== 'nest_placement') {
                        continue;
                    }

                    $practice->execute($flock, [
                        'practice_type' => 'nest_placement',
                        'plan_activity_id' => $activity->public_id,
                        'occurred_at' => $now->toIso8601String(),
                        'notes' => 'Colocacion de nidos ficticia para la demostracion.',
                        'idempotency_key' => $this->key($key),
                    ], $actor, 'seeder');
                }
            }
        });
    }

    private function key(string $value): string
    {
        return 'defe0000-0000-4000-8000-'.substr(hash('sha256', $value), 0, 12);
    }
}
