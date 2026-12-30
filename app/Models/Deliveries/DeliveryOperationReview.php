<?php

namespace App\Models\Deliveries;

use App\Models\CustomersAndAccounts\CustomerOperation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $public_id
 * @property string $status
 * @property array<string, mixed> $snapshot
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $decision_reason
 * @property CustomerOperation $submission
 * @property CustomerOperation|null $decision
 */
final class DeliveryOperationReview extends Model
{
    public const string PENDING = 'pending';

    public const string APPROVED = 'approved';

    public const string REJECTED = 'rejected';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'occurred_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<CustomerOperation, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(CustomerOperation::class, 'submission_id');
    }

    /** @return BelongsTo<CustomerOperation, $this> */
    public function decision(): BelongsTo
    {
        return $this->belongsTo(CustomerOperation::class, 'decision_id');
    }
}
