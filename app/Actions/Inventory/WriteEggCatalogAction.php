<?php

namespace App\Actions\Inventory;

use App\DTO\AuditAndTraceability\AuditEntryData;
use App\Exceptions\Inventory\InventoryConflict;
use App\Interfaces\AuditAndTraceability\AuditRecorder;
use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggPresentationPrice;
use App\Models\Inventory\EggType;
use App\Models\User;
use App\Services\Inventory\EggPresentationCatalog;
use App\Services\Inventory\EggPresentationPriceResolver;
use App\ValueObjects\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class WriteEggCatalogAction
{
    public function __construct(private EggPresentationCatalog $catalog, private EggPresentationPriceResolver $resolver, private AuditRecorder $audit) {}

    private function begin(User $actor, bool $createOnly = false): void
    {
        if (! $actor->hasRole('admin')) {
            throw new AuthorizationException;
        }
        if ($createOnly) {
            // Serializa el alta con el resto del catálogo, incluso durante repartos activos.
            $this->catalog->lock();

            return;
        }
        $this->catalog->assertEditable();
    }

    public function saveOption(User $actor, EggType|EggColor $option, array $data): EggType|EggColor
    {
        return DB::transaction(function () use ($actor, $option, $data) {
            $this->begin($actor);
            $model = $option->exists ? $option->newQuery()->findOrFail($option->getKey()) : $option;
            $before = $model->exists ? $model->only(['name', 'is_active']) : [];
            if (isset($data['name']) && $model->newQuery()->when($model->exists, fn ($q) => $q->whereKeyNot($model->getKey()))->whereRaw('lower(btrim(name)) = lower(btrim(?))', [$data['name']])->exists()) {
                throw ValidationException::withMessages(['name' => 'Ya existe una opción con ese nombre.']);
            }
            $model->fill($data);
            if (! $model->exists || $model->isDirty()) {
                $model->save();
                $this->record($actor, $model, $model instanceof EggType ? 'egg_type' : 'egg_color', $before, $model->only(['name', 'is_active']));
            }

            return $model;
        }, 3);
    }

    /** Un precio nulo indica el retiro explícito de la excepción. */
    public function price(User $actor, EggPresentation $presentation, EggType $type, EggColor $color, ?int $amount, bool $createOnly = false): EggPresentationPrice
    {
        return DB::transaction(function () use ($actor, $presentation, $type, $color, $amount, $createOnly) {
            $this->begin($actor, $createOnly && $amount !== null);
            $unit = EggPresentation::query()->findOrFail($presentation->id);
            $key = $this->resolver->combination(EggType::query()->findOrFail($type->id), EggColor::query()->findOrFail($color->id));
            $price = $unit->prices()->firstOrNew($key);
            if ($createOnly && $price->exists) {
                throw new InventoryConflict('Ya existe un precio específico para esta combinación. Actualizá el listado de precios.');
            }
            $context = ['presentation_id' => $unit->code, ...$key, 'currency' => Money::CURRENCY];
            $before = $price->exists ? [...$context, 'unit_price' => $price->unit_price] : [];
            if ($amount === null) {
                if (! $price->exists) {
                    abort(404);
                }
                $price->delete();
                $after = [];
            } else {
                $price->unit_price = $amount;
                if (! $price->isDirty()) {
                    return $price;
                }
                $price->save();
                $after = [...$context, 'unit_price' => $amount];
            }
            $this->record($actor, $price, 'egg_presentation_price', $before, $after);

            return $price;
        }, 3);
    }

    private function record(User $actor, Model $model, string $kind, array $before, array $after): void
    {
        [$event, $description] = match (true) {
            ! $before => ['created', 'Alta'],
            ! $after => ['deleted', 'Baja'],
            default => ['updated', 'Modificación'],
        };
        $label = match ($kind) {
            'egg_type' => 'tipo de huevo',
            'egg_color' => 'color de huevo',
            default => 'precio específico de presentación',
        };
        $this->audit->record(AuditEntryData::forSubject(subject: $model, actor: $actor, logName: 'inventory', event: $kind.'_'.$event, description: $description.' de '.$label, properties: ['subject_snapshot' => $after ?: $before, 'result' => 'success'], attributeChanges: ['old' => $before, 'new' => $after], source: 'api'));
    }
}
