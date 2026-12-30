<?php

namespace App\Models\Deliveries;

use App\Enums\Deliveries\DeliveryStatus;
use App\Models\CustomersAndAccounts\CustomerAccountMovement;
use App\Models\CustomersAndAccounts\CustomerOperation;
use App\Models\FarmStructure\ProductionUnit;
use App\Models\User;
use App\Models\Vehicles\Vehicle;
use App\Models\Vehicles\VehicleUsage;
use Database\Factories\Deliveries\DeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property Collection<int, CustomerAccountMovement> $accountMovements
 * @property int $id
 * @property string $public_id
 * @property int $driver_id
 * @property int|null $production_unit_id
 * @property bool $started_without_load
 * @property string|null $vehicle_reference
 * @property int|null $vehicle_id
 * @property int|null $vehicle_usage_id
 * @property DeliveryStatus $status
 * @property int $loaded_quantity
 * @property int $returned_quantity
 * @property string $start_idempotency_key
 * @property string $start_request_hash
 * @property string|null $close_idempotency_key
 * @property string|null $close_request_hash
 * @property Carbon $started_at
 * @property Carbon|null $closed_at
 * @property string|null $close_notes
 * @property array<string, mixed>|null $automatic_close
 * @property array<string, mixed>|null $reconciliation
 */
#[Fillable([
    'public_id', 'driver_id', 'vehicle_id', 'vehicle_usage_id', 'vehicle_snapshot', 'production_unit_id', 'started_without_load', 'vehicle_reference', 'status',
    'loaded_quantity', 'returned_quantity', 'returned_items', 'return_production_unit_id', 'start_idempotency_key', 'start_request_hash',
    'close_idempotency_key', 'close_request_hash', 'started_at', 'closed_at', 'close_notes',
])]
class Delivery extends Model
{
    /** @use HasFactory<DeliveryFactory> */
    use HasFactory;

    public const string CLOSING_TIMEZONE = 'America/Montevideo';

    protected static function booted(): void
    {
        static::creating(function (self $delivery): void {
            $delivery->public_id ??= (string) Str::ulid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return array<string, string> */
    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'status' => DeliveryStatus::class,
            'started_without_load' => 'boolean',
            'loaded_quantity' => 'integer',
            'returned_quantity' => 'integer',
            'returned_items' => 'array',
            'financial_snapshot' => 'array',
            'automatic_close' => 'array',
            'reconciliation' => 'array',
            'vehicle_snapshot' => 'array',
            'started_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<VehicleUsage, $this> */
    public function vehicleUsage(): BelongsTo
    {
        return $this->belongsTo(VehicleUsage::class, 'vehicle_usage_id');
    }

    /** @return BelongsTo<ProductionUnit, $this> */
    public function productionUnit(): BelongsTo
    {
        return $this->belongsTo(ProductionUnit::class);
    }

    /** @return BelongsTo<ProductionUnit, $this> */
    public function returnProductionUnit(): BelongsTo
    {
        return $this->belongsTo(ProductionUnit::class, 'return_production_unit_id');
    }

    /** @return HasMany<DeliveryLoad, $this> */
    public function loads(): HasMany
    {
        return $this->hasMany(DeliveryLoad::class);
    }

    /** @return HasMany<DeliveryStop, $this> */
    public function stops(): HasMany
    {
        return $this->hasMany(DeliveryStop::class);
    }

    /** @return HasMany<DeliveryOperationReview, $this> */
    public function operationReviews(): HasMany
    {
        return $this->hasMany(DeliveryOperationReview::class);
    }

    public function needsPhysicalReconciliation(): bool
    {
        return $this->automatic_close !== null
            && ($this->reconciliation === null || ($this->reconciliation['requires_review'] ?? false));
    }

    /** @return HasMany<CustomerOperation, $this> */
    public function stopCorrections(): HasMany
    {
        return $this->hasMany(CustomerOperation::class)->where('kind', CustomerOperation::DELIVERY_STOP_CORRECTION)->orderBy('id');
    }

    /** @return HasMany<DeliveryLocationPoint, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(DeliveryLocationPoint::class);
    }

    /** @return HasOne<DeliveryLocationPoint, $this> */
    public function latestLocation(): HasOne
    {
        return $this->hasOne(DeliveryLocationPoint::class)->latestOfMany('captured_at');
    }

    /** @return HasMany<CustomerAccountMovement, $this> */
    public function accountMovements(): HasMany
    {
        return $this->hasMany(CustomerAccountMovement::class);
    }
}
