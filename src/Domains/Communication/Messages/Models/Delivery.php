<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Communication\Messages\Actions\RecordDeliveryOnMessageAction;
use Kanvas\Communication\Messages\DataTransferObject\ConversationRef;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Models\BaseModel;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use Kanvas\Communication\Reports\Models\DailyStat;
use Kanvas\Communication\Support\TransportManager;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Services\LeadMessageLedgerService;

/**
 * One channel's attempt at a request. `status` is the outcome callers see; `events_closed_at` is a
 * separate fact — whether the provider can still report on the message — because a delivered
 * message can still be read, bounced or complained about.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property int $request_id
 * @property int|null $connection_id
 * @property ChannelTypeEnum $channel
 * @property string|null $provider
 * @property string|null $to_address
 * @property DeliveryStatusEnum $status
 * @property string|null $external_id
 * @property string|null $error_code
 * @property string|null $error
 * @property array|null $warnings
 * @property int $activation_version
 * @property int|null $message_id
 * @property Carbon|null $accepted_at
 * @property Carbon|null $last_event_at
 * @property Carbon|null $events_closed_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $opened_at
 * @property Carbon|null $clicked_at
 * @property Carbon|null $bounced_at
 * @property Carbon|null $complained_at
 * @property Carbon|null $unsubscribed_at
 * @property int $open_count
 * @property int $click_count
 * @property Carbon|null $stats_day the company's own date of `created_at`, the row it counts on in
 *                                  communication_daily_stats
 */
class Delivery extends BaseModel
{
    use UuidTrait;

    public const string RECIPIENT_OPTED_OUT = 'recipient_opted_out';

    protected $table = 'communication_deliveries';

    protected $attributes = [
        'is_deleted' => 0,
    ];

    protected static function booted(): void
    {
        // The day is fixed when the delivery is made, so every later event counts on the same row. A
        // delivery older than the totals is dated by the rebuild alone: a copy loaded before the rebuild
        // dated it would otherwise count it a second time on its next save.
        static::saving(static function (Delivery $delivery): void {
            if (! $delivery->exists || $delivery->isDirty('created_at')) {
                $delivery->stats_day = $delivery->localDay();
            }
        });

        static::created(static fn (Delivery $delivery) => DailyStat::recordCreated($delivery));
        static::updated(static fn (Delivery $delivery) => DailyStat::recordUpdated($delivery));
        static::updated(static fn (Delivery $delivery) => LeadMessageLedgerService::recordDeliveryUpdate($delivery));
    }

    protected function casts(): array
    {
        return [
            'channel' => ChannelTypeEnum::class,
            'status' => DeliveryStatusEnum::class,
            'warnings' => Json::class,
            'activation_version' => 'integer',
            'attempts' => 'integer',
            'is_deleted' => 'boolean',
            'accepted_at' => 'datetime',
            'last_event_at' => 'datetime',
            'events_closed_at' => 'datetime',
            'delivered_at' => 'datetime',
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
            'bounced_at' => 'datetime',
            'complained_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'open_count' => 'integer',
            'click_count' => 'integer',
            'stats_day' => 'date',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(Request::class, 'request_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'connection_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeliveryEvent::class, 'delivery_id');
    }

    /**
     * The delivery a provider is reporting on, by the id it gave the message. The caller adds the
     * tenant it knows: the receiver's company, or only its app when one receiver serves several.
     *
     * @param list<string>|string $providers
     * @param list<string>|string $externalIds
     */
    public function scopeReportedBy(Builder $query, array|string $providers, array|string $externalIds): Builder
    {
        return $query
            ->whereIn('provider', (array) $providers)
            ->whereIn('external_id', (array) $externalIds);
    }

    /**
     * Narrowed through its request, inside this database: the request carries the person, lead,
     * campaign, sender and record, and the organizations the person belonged to at the send.
     */
    public function scopeMatchingReport(Builder $query, ReportFilter $filter): Builder
    {
        if ($filter->channel !== null) {
            $query->where($this->qualifyColumn('channel'), $filter->channel->value);
        }

        if (! $filter->narrowsRequests()) {
            return $query;
        }

        $requests = Request::query()
            ->select('id')
            ->when($filter->peopleId !== null, fn (Builder $q) => $q->where('people_id', $filter->peopleId))
            ->when($filter->leadId !== null, fn (Builder $q) => $q->where('leads_id', $filter->leadId))
            ->when($filter->campaignId !== null, fn (Builder $q) => $q->where('lead_campaigns_id', $filter->campaignId))
            ->when($filter->campaignsOnly, fn (Builder $q) => $q->whereNotNull('lead_campaigns_id'))
            ->when($filter->userId !== null, fn (Builder $q) => $q->where('users_id', $filter->userId))
            ->when($filter->senderType !== null, fn (Builder $q) => $q->where('sender->type', $filter->senderType))
            ->when(
                $filter->entityId !== null,
                fn (Builder $q) => $q->where('entity_type', $filter->entityType)->where('entity_id', $filter->entityId)
            )
            ->when(
                $filter->organizationId !== null,
                fn (Builder $q) => $q->whereIn(
                    'id',
                    fn ($organizations) => $organizations
                        ->select('request_id')
                        ->from('communication_request_organizations')
                        ->where('organizations_id', $filter->organizationId)
                )
            );

        return $query->whereIn($this->qualifyColumn('request_id'), $requests);
    }

    private function localDay(): string
    {
        return self::dayOn($this->created_at ?? Carbon::now(), $this->company);
    }

    /**
     * The company's own date of a moment, on the clock its reports read.
     */
    public static function dayOn(CarbonInterface $at, ?Companies $company): string
    {
        $timezone = $company !== null
            ? AnalyticsRequest::timezoneFor([], $company)
            : (string) (config('app.timezone') ?? 'UTC');

        return $at->copy()->setTimezone($timezone)->toDateString();
    }

    /**
     * The conversation this delivery belongs to, as its provider names it: the channel its message
     * is filed on, which is the one the answer to it arrives on.
     */
    public function conversation(): ConversationRef
    {
        // Not `$this->connection`: inside a model that is Eloquent's own database connection name.
        $connection = $this->getRelationValue('connection');

        return new TransportManager()
            ->for($connection->provider, $this->channel)
            ->conversation($connection, (string) $this->to_address);
    }

    /**
     * The columns one event about this delivery writes: each outcome it proves keeps the earliest
     * time an event proved it, so events that arrive out of order leave the same row as in order;
     * every open and click is counted.
     *
     * @return array<string, mixed>
     */
    public function outcomeChanges(DeliveryOutcomeEnum $outcome, CarbonInterface $at): array
    {
        $changes = [];

        foreach ($outcome->withImplied() as $reached) {
            $known = $this->{$reached->column()};

            if ($known === null || $at->lt($known)) {
                $changes[$reached->column()] = $at;
            }
        }

        $counter = $outcome->counter();

        if ($counter !== null) {
            $changes[$counter] = (int) $this->{$counter} + 1;
        }

        return $changes;
    }

    /**
     * Whether the provider took the message. Anything else is a send the caller has to report.
     */
    public function wasAccepted(): bool
    {
        return $this->status === DeliveryStatusEnum::ACCEPTED;
    }

    /**
     * Ends the delivery without a vendor call. Closed in the same write: nothing was sent, so no
     * provider event can ever arrive for it. A message already filed for it shows why.
     */
    public function finishWithoutSending(DeliveryStatusEnum $status, string $errorCode, ?string $error = null): void
    {
        $this->forceFill([
            'status' => $status,
            'error_code' => $errorCode,
            'error' => $error,
            'events_closed_at' => now(),
        ])->saveOrFail();

        new RecordDeliveryOnMessageAction($this)->execute();
    }

    /**
     * The provider refused because the recipient unsubscribed with it directly. Kept as a warning,
     * so a caller can tell an opt-out from a fault without knowing each vendor's error codes.
     */
    public function markRecipientOptedOut(): void
    {
        $this->warnings = array_values(array_unique([...($this->warnings ?? []), self::RECIPIENT_OPTED_OUT]));
        $this->saveOrFail();
    }

    public function recipientOptedOut(): bool
    {
        return in_array(self::RECIPIENT_OPTED_OUT, $this->warnings ?? [], true);
    }
}
