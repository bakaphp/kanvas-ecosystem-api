<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Models;

use Baka\Support\Str;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Services\EventSubscriptionRegistry;
use Kanvas\NervousSystem\Models\BaseModel;
use Override;

/**
 * An agent that is woken when a ledger event of one exact type is appended for its company.
 *
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $users_id
 * @property int $agent_id
 * @property string $event_type
 * @property string|null $instruction what the agent is told when this event wakes it
 * @property bool $is_active
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 * @property bool $is_deleted
 */
class EventSubscription extends BaseModel
{
    use UuidTrait;

    /**
     * What the wake itself writes on the ledger. Never subscribable: an agent that heard its own
     * wake would be woken by it again.
     */
    public const string RESERVED_PREFIX = 'ledger.agent.';

    protected $table = 'nervous_system_event_subscriptions';

    protected $guarded = [];

    #[Override]
    protected static function booted(): void
    {
        static::saving(static function (self $subscription): void {
            $subscription->event_type = trim((string) $subscription->event_type);

            if ($subscription->event_type === '' || Str::startsWith($subscription->event_type, self::RESERVED_PREFIX)) {
                throw new ValidationException(
                    'An agent cannot subscribe to "' . $subscription->event_type . '": pick a ledger event type '
                    . 'that does not start with ' . self::RESERVED_PREFIX
                );
            }
        });

        static::saved(static fn (self $subscription) => EventSubscriptionRegistry::forget(
            (int) $subscription->apps_id,
            (int) $subscription->companies_id
        ));
        static::deleted(static fn (self $subscription) => EventSubscriptionRegistry::forget(
            (int) $subscription->apps_id,
            (int) $subscription->companies_id
        ));
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_deleted' => 'boolean',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }
}
