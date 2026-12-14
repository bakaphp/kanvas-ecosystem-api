<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Messages\Enums\OperationKindEnum;
use Kanvas\Communication\Models\BaseModel;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * What a caller asked to be said, written before any vendor is called — so a crash between the
 * decision to send and the send leaves a row to resume from rather than a message nobody remembers.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int|null $users_id
 * @property OperationKindEnum $kind
 * @property int|null $people_id
 * @property People|null $people
 * @property array $content
 * @property array|null $sender
 * @property int|null $reply_to_message_id
 * @property int|null $filed_message_id
 * @property int|null $campaign_recipient_id
 * @property int|null $leads_id
 * @property int|null $lead_campaigns_id
 * @property string|null $entity_type
 * @property int|null $entity_id
 * @property Carbon|null $organizations_recorded_at set at the send, even when the person was in none
 * @property Lead|null $lead
 * @property Campaign|null $campaign
 * @property Model|null $entity
 */
class Request extends BaseModel
{
    use UuidTrait;

    protected $table = 'communication_requests';

    protected $attributes = [
        'is_deleted' => 0,
    ];

    protected function casts(): array
    {
        return [
            'kind' => OperationKindEnum::class,
            'content' => Json::class,
            'sender' => Json::class,
            'channels' => Json::class,
            'is_deleted' => 'boolean',
            'organizations_recorded_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'request_id');
    }

    public function people(): BelongsTo
    {
        return $this->belongsTo(People::class, 'people_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'leads_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'lead_campaigns_id');
    }

    /**
     * The record the send concerns, on its own database: no foreign key, as with `leads_id`.
     */
    public function entity(): MorphTo
    {
        return $this->morphTo('entity', 'entity_type', 'entity_id');
    }

    /**
     * A send to an address that is no person's (a colleague's notification, a teammate's email).
     * There is no conversation to file it in, on the first attempt or on a retry.
     */
    public function isToAddress(): bool
    {
        return $this->kind === OperationKindEnum::SEND && $this->people_id === null;
    }
}
