<?php

namespace Database\Seeders\ManagementPlans;

use App\Actions\ManagementPlans\RecordVaccinationApplicationAction;
use App\Actions\SuppliersAndCatalogs\CreateVaccineAction;
use App\Enums\ManagementPlans\ScheduledActivityType;
use App\Enums\Notifications\AlertTimingType;
use App\Interfaces\Clock;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\Lots\Flock;
use App\Models\Lots\FlockMovement;
use App\Models\ManagementPlans\FlockPlanActivity;
use App\Models\SuppliersAndCatalogs\Supplier;
use App\Models\SuppliersAndCatalogs\Vaccine;
use App\Models\User;
use App\Services\ManagementPlans\ScheduledPlanActivities;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DemoVaccinationHistorySeeder extends Seeder
{
    private const DEMO_FLOCKS = [
        'DEMO-FEEDING', 'DEMO-LOT-A', 'DEMO-LOT-B', 'DEMO-LOT-C', 'DEMO-LOT-D',
        'DEMO-LOT-E', 'DEMO-LOT-F', 'LOT-EGG-TEST', 'LOT-FEED-TEST', 'LOT-PESAJE-TEST',
        'DEMO-EGG-PROD', 'DEMO-EGG-SANTA-CLARA-HIST',
    ];

    private const LEAVE_PENDING = ['LOT-EGG-TEST', 'DEMO-EGG-SANTA-CLARA-HIST'];

    public function run(
        ScheduledPlanActivities $activities,
        RecordVaccinationApplicationAction $record,
        CreateVaccineAction $createVaccine,
        Clock $clock,
    ): void {
        if (! app()->environment('local') && ! (app()->environment('production') && config('app.demo_db_reset_enabled'))) {
            return;
        }

        DB::transaction(function () use ($activities, $record, $createVaccine, $clock): void {
            $actor = User::query()->where('email', config('auth.admin.email'))->lockForUpdate()->firstOrFail();
            $now = $clock->now()->setTimezone((string) config('lots.timezone'));
            $demoVaccine = null;
            $flocks = Flock::query()->whereIn('code', self::DEMO_FLOCKS)->get()->keyBy('public_id');

            foreach (ProductionUnit::query()->whereKey($flocks->pluck('production_unit_id')->unique())->get() as $unit) {
                $through = $now->startOfDay()->subDays(AlertTimingType::VaccinationDue->thresholds($unit)->firstDay());
                foreach ($activities->pending(ScheduledActivityType::Vaccination, $unit->id, $now, $through) as $key => $item) {
                    $flock = $flocks->get($item['flock_id']);
                    if ($flock === null) {
                        continue;
                    }

                    $activity = FlockPlanActivity::query()->where('public_id', $item['entity_id'])->firstOrFail();
                    if (in_array($flock->code, self::LEAVE_PENDING, true) && $activity->start_week === 16) {
                        continue;
                    }

                    $vaccine = $activity->catalog_id !== null
                        ? Vaccine::query()->findOrFail($activity->catalog_id)
                        : ($demoVaccine ??= $this->demoVaccine($createVaccine, $actor));
                    $lastMovement = FlockMovement::query()->where(fn ($query) => $query
                        ->where('source_flock_id', $flock->id)->orWhere('destination_flock_id', $flock->id))
                        ->max('occurred_at');
                    $occurredAt = $item['due']->setTime(12, 0)->max($flock->established_at);
                    if (is_string($lastMovement)) {
                        $occurredAt = $occurredAt->max(CarbonImmutable::parse($lastMovement));
                    }

                    $record->execute($flock, [
                        'vaccine_id' => $vaccine->public_id,
                        'plan_activity_id' => $activity->public_id,
                        'occurred_at' => $occurredAt->min($now)->toIso8601String(),
                        'notes' => 'Registro ficticio para la demostracion.',
                        'idempotency_key' => '6eca0000-0000-4000-8000-'.substr(hash('sha256', $key), 0, 12),
                    ], $actor, 'seeder');
                }
            }
        });
    }

    private function demoVaccine(CreateVaccineAction $createVaccine, User $actor): Vaccine
    {
        $existing = Vaccine::query()->whereHas('product', fn ($query) => $query->where('sku', 'VAC-DEMO-HIST'))->first();
        if ($existing !== null) {
            return $existing;
        }

        return $createVaccine->execute([
            'sku' => 'VAC-DEMO-HIST',
            'name' => 'Vacuna de demostracion',
            'description' => 'Producto ficticio para ilustrar el historial del plan de manejo.',
            'supplier_id' => Supplier::query()->where('normalized_name', 'agroinsumos del sur')->firstOrFail()->id,
            'idempotency_key' => '6eca0000-0000-4000-8000-000000000001',
        ], $actor, 'seeder');
    }
}
