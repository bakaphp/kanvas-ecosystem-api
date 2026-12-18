<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Reporting\LeadActivity;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Actions\BuildAssistedSalesAttributionAction;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AnalyticsBucketEnum;
use Kanvas\Analytics\Enums\AttributionPopulationEnum;
use Kanvas\Analytics\Support\RepCredit;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Social\Enums\MessageChannelEnum;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Repositories\MessagesTypesRepository;

/**
 * Builds one company's lead activity rows from their sources. Leads live on `crm`, messages on
 * `social`, sends on `workflow` and events on `event`: every row is lookups by id, never a
 * cross-connection join.
 *
 * A message reaches its lead through the `app_module_message` row that names it, or else through
 * the person, where the person's lead open at the time wins. The lead is picked among all of the
 * company's, test leads included, and the row carries `is_test`: filtering first would hand a test
 * lead's activity to a sibling lead.
 *
 * A source row that stopped counting (a deleted message, an event no longer on a lead) is written
 * with no lead and no rep, which takes it out of every number without a delete.
 */
final class LeadActivityRows
{
    private const int CHUNK = 1000;
    private const int SOLD_CHUNK = 500;

    /**
     * A retried delivery keeps its first created_at while its message is dated on the retry.
     */
    private const int DELIVERY_RETRY_DAYS = 30;

    /**
     * How old a send can be and still have a late outcome (an email opened the next day) picked up
     * by the look-back. `communication_deliveries` has no index on `updated_at`, so the search runs
     * on its tenant + created_at index; the nightly pass covers the older sends.
     */
    private const int OUTCOME_LOOK_BACK_DAYS = 3;

    private const array LEAD_ONLY_KINDS = [
        LeadActivityKindEnum::LEAD_CREATED->value,
        LeadActivityKindEnum::LEAD_SOLD->value,
    ];

    private const array LEAD_COLUMNS = [
        'id',
        'people_id',
        'leads_owner_id',
        'leads_sources_id',
        'leads_status_id',
        'is_test',
        'is_deleted',
        'created_at',
        'closed_at',
    ];

    private readonly RepCredit $credit;
    private readonly ?BusinessHours $hours;

    /** @var array<int, int> message type id => position */
    private readonly array $typeIds;

    /** @var array<int, int> */
    private readonly array $emailTypeIds;

    /** @var list<int> */
    private readonly array $soldStatusIds;

    public function __construct(
        private readonly AppInterface $app,
        private readonly Companies $company,
    ) {
        $this->credit = new RepCredit($app, $company);
        $hours = new BusinessHours($company);
        $this->hours = $hours->hasSchedule() ? $hours : null;
        $this->typeIds = array_flip(MessagesTypesRepository::getCommunicationTypeIds($app));
        $this->emailTypeIds = array_flip(
            MessagesTypesRepository::getCommunicationTypeIds($app, MessageChannelEnum::EMAIL)
        );
        $this->soldStatusIds = LeadStatus::soldIdsFor($app, $company);
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    public function all(): iterable
    {
        $messages = $this->messages()->where('is_deleted', 0)->where('is_locked', 0);
        $sold = $this->liveLeads()
            ->whereIn('leads_status_id', $this->soldStatusIds ?: [0])
            ->whereNotNull('closed_at');

        yield from $this->inChunks($this->ids($messages), $this->messageRows(...));
        yield from $this->inChunks(
            $this->ids($this->aiBookings()->where('is_deleted', 0)),
            $this->appointmentRows(...)
        );
        yield from $this->inChunks($this->ids($this->handoffs()), $this->handoffRows(...));
        yield from $this->inChunks($this->ids($this->liveLeads()), $this->createdRows(...));
        yield from $this->inChunks($this->ids($sold), $this->soldRows(...), self::SOLD_CHUNK);
    }

    /**
     * @param array<int, int> $activityIds
     *
     * @return iterable<array<string, mixed>>
     */
    public function only(array $activityIds): iterable
    {
        foreach (LeadActivityKindEnum::sourceIds($activityIds) as $source => $ids) {
            $rows = match ($source) {
                LeadActivityKindEnum::SOURCE_MESSAGE => $this->messageRows(...),
                LeadActivityKindEnum::SOURCE_EVENT => $this->appointmentRows(...),
                LeadActivityKindEnum::SOURCE_HANDOFF => $this->handoffRows(...),
                LeadActivityKindEnum::SOURCE_LEAD_CREATED => $this->createdRows(...),
                LeadActivityKindEnum::SOURCE_LEAD_SOLD => $this->soldRows(...),
                default => null,
            };

            if ($rows !== null) {
                yield from $this->inChunks($ids, $rows, self::SOLD_CHUNK);
            }
        }
    }

    /**
     * The companies `since()` would find something for: its own reads, asked once for the whole app
     * instead of once per company. A read added to `since()` has to be added here, or the scheduled
     * look-back never visits the company it would have found.
     *
     * @return list<int>
     */
    public static function companiesTouchedSince(AppInterface $app, CarbonInterface $since): array
    {
        $ofApp = fn (Builder $query): Builder => $query->where('apps_id', $app->getId())->distinct();

        return array_values(array_unique(array_map('intval', [
            ...$ofApp(Message::query()->withTrashed()->toBase())
                ->whereNotNull('sender_type')
                ->where('created_at', '>=', $since)
                ->pluck('companies_id')
                ->all(),
            ...self::touchedSince($ofApp(Event::query()->withTrashed()->toBase()), $since)
                ->where('booked_by_ai', 1)
                ->where('resources_type', Lead::class)
                ->pluck('companies_id')
                ->all(),
            ...$ofApp(LeadHandOffNotification::query()->toBase())
                ->where('created_at', '>=', $since)
                ->pluck('companies_id')
                ->all(),
            ...$ofApp(Lead::query()->toBase())->where('updated_at', '>=', $since)->pluck('companies_id')->all(),
            ...self::outcomesSince($ofApp(Delivery::query()->toBase()), $since)->pluck('companies_id')->all(),
        ])));
    }

    /**
     * @return iterable<array<string, mixed>>
     */
    public function since(CarbonInterface $since): iterable
    {
        // Both values of is_deleted, spelled out, so the tenant + created_at index still applies:
        // a message deleted inside the window has to lose its row.
        $created = $this->messages()->whereIn('is_deleted', [0, 1])->where('created_at', '>=', $since);

        yield from $this->inChunks($this->ids($created), $this->messageRows(...));
        yield from $this->inChunks($this->olderMessagesTouchedSince($since), $this->messageRows(...));
        yield from $this->inChunks(
            $this->ids(self::touchedSince($this->aiBookings(), $since)),
            $this->appointmentRows(...)
        );
        yield from $this->inChunks(
            $this->ids($this->handoffs()->where('created_at', '>=', $since)),
            $this->handoffRows(...)
        );

        $changedLeads = $this->tenantLeads()->where('leads.updated_at', '>=', $since)->pluck('id')->all();
        foreach (array_chunk($changedLeads, self::SOLD_CHUNK) as $leadIds) {
            yield from $this->leadRows(array_map('intval', $leadIds));
        }
    }

    /**
     * Everything a changed lead touches: its own two rows, and the rows already written for it when
     * the owner, source, person or test flag they copied is no longer the lead's.
     *
     * @param list<int> $leadIds
     *
     * @return iterable<array<string, mixed>>
     */
    private function leadRows(array $leadIds): iterable
    {
        yield from $this->createdRows($leadIds);

        $leads = $this->leads($leadIds);
        $onFile = LeadActivityDefinition::query($this->app, $this->company)
            ->whereIn('lead_id', $leadIds)
            ->distinct()
            ->get(['lead_id', 'kind', 'people_id', 'owner_id', 'source_id', 'is_test']);

        $sold = array_keys(array_filter($leads, $this->isSold(...)));
        $hadSoldRow = $onFile->where('kind', LeadActivityKindEnum::LEAD_SOLD->value)->pluck('lead_id')->all();
        yield from $this->soldRows(array_values(array_unique(array_map('intval', [...$sold, ...$hadSoldRow]))));

        $stale = $onFile
            ->whereNotIn('kind', self::LEAD_ONLY_KINDS)
            ->reject(function (object $row) use ($leads): bool {
                $lead = $leads[(int) $row->lead_id] ?? null;

                return $lead !== null
                    && (int) $row->people_id === (int) $lead->people_id
                    && (int) $row->owner_id === (int) $lead->leads_owner_id
                    && (int) $row->source_id === (int) $lead->leads_sources_id
                    && (int) $row->is_test === (int) $lead->is_test;
            })
            ->pluck('lead_id')
            ->unique()
            ->all();

        if ($stale === []) {
            return;
        }

        yield from $this->only(
            LeadActivityDefinition::query($this->app, $this->company)
                ->whereIn('lead_id', $stale)
                ->whereNotIn('kind', self::LEAD_ONLY_KINDS)
                ->pluck('activity_id')
                ->all()
        );
    }

    /**
     * Messages from before the window that the window changed: a customer message a rep has now
     * answered, and a send whose outcome arrived.
     *
     * @return list<int>
     */
    private function olderMessagesTouchedSince(CarbonInterface $since): array
    {
        $repMessages = $this->messages()
            ->where('is_deleted', 0)
            ->where('sender_type', MessageSenderTypeEnum::USER->value)
            ->where('created_at', '>=', $since)
            ->pluck('id');

        $answered = [];
        foreach ($repMessages->chunk(self::CHUNK) as $chunk) {
            $answered = [
                ...$answered,
                ...$this->messages()
                    ->whereIn('response_message_id', $chunk->all())
                    ->where('created_at', '<', $since)
                    ->pluck('id')
                    ->all(),
            ];
        }

        $outcomes = self::outcomesSince($this->tenant(Delivery::query()->toBase()), $since)
            ->pluck('message_id')
            ->all();

        return array_values(array_unique(array_map('intval', [...$answered, ...$outcomes])));
    }

    /**
     * @param list<int> $ids
     *
     * @return iterable<array<string, mixed>>
     */
    private function messageRows(array $ids): iterable
    {
        $messages = $this->messages(communicationOnly: false)->whereIn('id', $ids)->get([
            'id',
            'people_id',
            'users_id',
            'message_types_id',
            'sender_type',
            'created_at',
            'response_message_id',
            'is_deleted',
            'is_locked',
        ])->keyBy('id');
        $counted = $messages->filter(
            fn (object $message): bool => ! $message->is_deleted
                && ! $message->is_locked
                && isset($this->typeIds[(int) $message->message_types_id])
        );

        $leadOf = $this->leadsOfMessages($counted);
        $owners = $this->credit->ownersForPeople(
            $counted->pluck('people_id')->filter()->unique()->map(fn ($id): int => (int) $id)->values()->all()
        );
        $answers = $this->answers($counted);
        $deliveries = $this->deliveries(
            $counted->where('sender_type', MessageSenderTypeEnum::AGENT->value)
        );

        foreach ($messages as $message) {
            $sender = MessageSenderTypeEnum::tryFrom((string) $message->sender_type);
            if ($sender === null) {
                continue;
            }

            $kind = LeadActivityKindEnum::forSender($sender);
            $id = (int) $message->id;
            $row = [
                'activity_id' => $kind->activityId($id),
                'kind' => $kind->value,
                'occurred_at' => $message->created_at,
            ];

            if (! $counted->has($message->id)) {
                yield $row;

                continue;
            }

            $lead = $leadOf[$id] ?? null;
            $peopleId = (int) $message->people_id;
            $answer = $answers[$id] ?? null;

            yield [
                ...$row,
                ...$this->leadColumns($lead),
                'people_id' => $lead->people_id ?? ($peopleId ?: null),
                'rep_id' => $this->repFor($sender, $message, $owners),
                'response_seconds' => $answer['seconds'] ?? null,
                'response_rep_id' => $answer !== null
                    ? $this->notTheAi($this->credit->forSender($answer['users_id'], $peopleId, $owners))
                    : null,
                'channel' => isset($this->emailTypeIds[(int) $message->message_types_id]) ? 'email' : 'messaging',
                ...($sender === MessageSenderTypeEnum::AGENT ? $this->outcome($deliveries[$id] ?? null) : []),
                'during_hours' => $this->duringHours($message->created_at),
            ];
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return iterable<array<string, mixed>>
     */
    private function appointmentRows(array $ids): iterable
    {
        $events = $this->tenant(Event::query()->withTrashed()->toBase())->whereIn('id', $ids)->get([
            'id',
            'resources_type',
            'resources_id',
            'booked_by_ai',
            'is_deleted',
            'created_at',
        ]);
        $leads = $this->leads($events->pluck('resources_id')->all());

        foreach ($events as $event) {
            $onLead = ! $event->is_deleted && $event->booked_by_ai && $event->resources_type === Lead::class;
            $lead = $onLead ? $leads[(int) $event->resources_id] ?? null : null;

            yield [
                'activity_id' => LeadActivityKindEnum::AI_APPOINTMENT->activityId((int) $event->id),
                'kind' => LeadActivityKindEnum::AI_APPOINTMENT->value,
                'occurred_at' => $event->created_at,
                ...$this->leadColumns($lead),
                'during_hours' => $this->duringHours($event->created_at),
            ];
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return iterable<array<string, mixed>>
     */
    private function handoffRows(array $ids): iterable
    {
        $notifications = $this->handoffs()->whereIn('id', $ids)->get();
        $leads = $this->leads($notifications->pluck('leads_id')->all());

        foreach ($notifications as $notification) {
            yield [
                'activity_id' => LeadActivityKindEnum::HANDOFF->activityId((int) $notification->id),
                'kind' => LeadActivityKindEnum::HANDOFF->value,
                'occurred_at' => $notification->created_at,
                ...$this->leadColumns($leads[(int) $notification->leads_id] ?? null),
                'handoff_type' => $notification->handoff_type,
                'handoff_sequence' => (int) $notification->sequence,
                'reason' => $notification->reason,
                'summary' => $notification->summary,
                'assigned_users_id' => $notification->assigned_users_id,
            ];
        }
    }

    /**
     * An id that is not a lead of this company writes nothing: the key is shared by every company
     * of the app, so an empty row for it would take the row from the company that owns it.
     *
     * @param list<int> $leadIds
     *
     * @return iterable<array<string, mixed>>
     */
    private function createdRows(array $leadIds): iterable
    {
        foreach ($this->leads($leadIds, withDeleted: true) as $leadId => $found) {
            $lead = $found->is_deleted ? null : $found;

            yield [
                'activity_id' => LeadActivityKindEnum::LEAD_CREATED->activityId($leadId),
                'kind' => LeadActivityKindEnum::LEAD_CREATED->value,
                'occurred_at' => $lead->created_at ?? null,
                ...$this->leadColumns($lead),
            ];
        }
    }

    /**
     * Sold and AI-assisted are BuildAssistedSalesAttributionAction's rules, asked about these leads
     * alone. A lead it does not return is not a sale (any more), so its row is written empty.
     *
     * @param list<int> $leadIds
     *
     * @return iterable<array<string, mixed>>
     */
    private function soldRows(array $leadIds): iterable
    {
        $leads = $this->leads($leadIds, withDeleted: true);
        $sold = array_keys(array_filter($leads, $this->isSold(...)));

        $assisted = $sold === [] ? [] : array_column(
            new BuildAssistedSalesAttributionAction(
                app: $this->app,
                company: $this->company,
                request: new AnalyticsRequest(
                    from: Carbon::createFromTimestamp(0),
                    to: Carbon::now()->addDay(),
                    bucket: AnalyticsBucketEnum::DAY,
                    timezone: 'UTC',
                ),
                population: AttributionPopulationEnum::SOLD,
                rowsPerPage: PHP_INT_MAX,
                onlyLeadIds: $sold,
            )->execute()['lead_rows'],
            'assisted_by_ai',
            'lead_id'
        );

        foreach (array_keys($leads) as $leadId) {
            $lead = isset($assisted[$leadId]) ? $leads[$leadId] : null;

            yield [
                'activity_id' => LeadActivityKindEnum::LEAD_SOLD->activityId($leadId),
                'kind' => LeadActivityKindEnum::LEAD_SOLD->value,
                'occurred_at' => $lead->closed_at ?? null,
                ...$this->leadColumns($lead),
                'assisted_by_ai' => $lead !== null ? (int) $assisted[$leadId] : null,
            ];
        }
    }

    /**
     * @param Collection<int, object> $messages
     *
     * @return array<int, object> message id => lead
     */
    private function leadsOfMessages(Collection $messages): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $linked = [];
        DB::connection(new Message()->getConnectionName())
            ->table('app_module_message')
            ->where('system_modules', Lead::class)
            ->whereIn('message_id', $messages->pluck('id')->all())
            ->orderBy('id')
            ->get(['message_id', 'entity_id'])
            ->each(function (object $row) use (&$linked): void {
                $linked[(int) $row->message_id] ??= (int) $row->entity_id;
            });

        $peopleIds = $messages->whereNotIn('id', array_keys($linked))->pluck('people_id')->filter()->unique();
        $leadsByPerson = $peopleIds->isEmpty() ? [] : $this->liveLeads()
            ->whereIn('leads.people_id', $peopleIds->all())
            ->orderBy('leads.created_at')
            ->get(self::LEAD_COLUMNS)
            ->groupBy('people_id')
            ->all();

        $linkedLeads = $this->leads(array_values($linked));
        $leadOf = [];

        foreach ($messages as $message) {
            $id = (int) $message->id;
            $lead = isset($linked[$id])
                ? $linkedLeads[$linked[$id]] ?? null
                : $this->personsLeadAt($leadsByPerson[$message->people_id] ?? null, (string) $message->created_at);

            if ($lead !== null) {
                $leadOf[$id] = $lead;
            }
        }

        return $leadOf;
    }

    /**
     * The person's lead open at the time: the newest one created by then, else the oldest.
     *
     * @param Collection<int, object>|null $leads oldest first
     */
    private function personsLeadAt(?Collection $leads, string $at): ?object
    {
        $chosen = $leads?->first();
        foreach ($leads ?? [] as $lead) {
            if ($lead->created_at !== null && $lead->created_at <= $at) {
                $chosen = $lead;
            }
        }

        return $chosen;
    }

    /**
     * Human replies only: the AI's sub-second answers would make a rep response time meaningless.
     * MarkLeadMessagesAsRespondedAction marks every unresponded message on the lead against one
     * reply, so three texts answered once are three waits.
     *
     * @param Collection<int, object> $messages
     *
     * @return array<int, array{users_id: int, seconds: int}> customer message id => the rep's answer
     */
    private function answers(Collection $messages): array
    {
        $waiting = $messages
            ->where('sender_type', MessageSenderTypeEnum::CONTACT->value)
            ->filter(fn (object $message): bool => $message->response_message_id && $message->people_id);

        if ($waiting->isEmpty()) {
            return [];
        }

        $replies = Message::query()
            ->whereIn('id', $waiting->pluck('response_message_id')->unique()->all())
            ->where('sender_type', MessageSenderTypeEnum::USER->value)
            ->where('is_deleted', 0)
            ->toBase()
            ->get(['id', 'users_id', 'created_at'])
            ->keyBy('id');

        $answers = [];
        foreach ($waiting as $message) {
            $reply = $replies[$message->response_message_id] ?? null;
            $seconds = $reply !== null
                ? (int) Carbon::parse($message->created_at)->diffInSeconds(Carbon::parse($reply->created_at), false)
                : -1;

            // A reply stamped before its inbound is clock skew or a backfill artifact.
            if ($seconds >= 0) {
                $answers[(int) $message->id] = ['users_id' => (int) $reply->users_id, 'seconds' => $seconds];
            }
        }

        return $answers;
    }

    /**
     * @param Collection<int, object> $sends
     *
     * @return array<int, object> message id => delivery
     */
    private function deliveries(Collection $sends): array
    {
        if ($sends->isEmpty()) {
            return [];
        }

        return Delivery::query()
            ->where('apps_id', $this->app->getId())
            ->where('companies_id', $this->company->getId())
            ->where('is_deleted', 0)
            // No index on message_id: the tenant + created_at index narrows it first.
            ->whereBetween('created_at', [
                Carbon::parse($sends->min('created_at'))->subDays(self::DELIVERY_RETRY_DAYS),
                Carbon::parse($sends->max('created_at'))->addDay(),
            ])
            ->whereIn('message_id', $sends->pluck('id')->all())
            ->toBase()
            ->get(['message_id', 'status', 'delivered_at', 'opened_at', 'bounced_at'])
            ->keyBy('message_id')
            ->all();
    }

    /**
     * @return array{recorded: int, delivered: int, opened: int, bounced: int, failed: int}
     */
    private function outcome(?object $delivery): array
    {
        $status = DeliveryStatusEnum::tryFrom((string) ($delivery->status ?? ''));

        return [
            'recorded' => (int) ($delivery !== null),
            'delivered' => (int) (($delivery->delivered_at ?? null) !== null
                || in_array($status, [DeliveryStatusEnum::DELIVERED, DeliveryStatusEnum::READ], true)),
            'opened' => (int) (($delivery->opened_at ?? null) !== null || $status === DeliveryStatusEnum::READ),
            'bounced' => (int) (($delivery->bounced_at ?? null) !== null),
            'failed' => (int) ($status === DeliveryStatusEnum::FAILED),
        ];
    }

    /**
     * @param array<int, int> $owners people id => lead owner
     */
    private function repFor(MessageSenderTypeEnum $sender, object $message, array $owners): ?int
    {
        $peopleId = (int) $message->people_id;
        if ($peopleId === 0) {
            return null;
        }

        return $this->notTheAi(
            $sender === MessageSenderTypeEnum::USER
                ? $this->credit->forSender((int) $message->users_id, $peopleId, $owners)
                : $owners[$peopleId] ?? null
        );
    }

    /**
     * The AI has its own Kanvas user and would otherwise rank as a rep.
     */
    private function notTheAi(?int $repId): ?int
    {
        return $repId !== null && $repId === $this->credit->aiAgentUserId() ? null : $repId;
    }

    private function duringHours(?string $at): ?int
    {
        return $at !== null && $this->hours !== null ? (int) $this->hours->isOpenAt(Carbon::parse($at)) : null;
    }

    private function isSold(object $lead): bool
    {
        return ! $lead->is_deleted
            && $lead->closed_at !== null
            && in_array((int) $lead->leads_status_id, $this->soldStatusIds, true);
    }

    /**
     * @return array<string, int|string|null> the columns every row copies from its lead
     */
    private function leadColumns(?object $lead): array
    {
        return [
            'lead_id' => $lead !== null ? (int) $lead->id : null,
            'lead_created_at' => $lead->created_at ?? null,
            'people_id' => $lead !== null ? (int) $lead->people_id : null,
            'owner_id' => $lead !== null ? (int) $lead->leads_owner_id : null,
            'source_id' => $lead !== null ? (int) $lead->leads_sources_id : null,
            'is_test' => $lead !== null ? (int) $lead->is_test : null,
        ];
    }

    /**
     * @param array<int, int|string|null> $ids
     *
     * @return array<int, object> lead id => the lead, of this company only
     */
    private function leads(array $ids, bool $withDeleted = false): array
    {
        $leads = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids))), self::CHUNK) as $chunk) {
            $query = $withDeleted ? $this->tenantLeads() : $this->liveLeads();

            foreach ($query->whereIn('id', $chunk)->get(self::LEAD_COLUMNS) as $lead) {
                $leads[(int) $lead->id] = $lead;
            }
        }

        return $leads;
    }

    private function tenantLeads(): Builder
    {
        return $this->tenant(Lead::query()->toBase());
    }

    private function liveLeads(): Builder
    {
        return $this->tenantLeads()->where('is_deleted', 0);
    }

    /**
     * Deleted rows included: Message and Event carry a global `is_deleted = 0` scope, and a row
     * deleted after it was written has to be read to be taken out.
     */
    private function messages(bool $communicationOnly = true): Builder
    {
        return $this->tenant(Message::query()->withTrashed()->toBase())
            ->whereNotNull('sender_type')
            ->when(
                $communicationOnly,
                fn (Builder $q) => $q->whereIn('message_types_id', array_keys($this->typeIds) ?: [0])
            );
    }

    private function aiBookings(): Builder
    {
        return $this->tenant(Event::query()->withTrashed()->toBase())
            ->where('booked_by_ai', 1)
            ->where('resources_type', Lead::class);
    }

    private function handoffs(): Builder
    {
        return $this->tenant(LeadHandOffNotification::query()->toBase());
    }

    private function tenant(Builder $query): Builder
    {
        return $query->where('apps_id', $this->app->getId())->where('companies_id', $this->company->getId());
    }

    private static function touchedSince(Builder $query, CarbonInterface $since): Builder
    {
        return $query->where(
            fn (Builder $q) => $q->where('created_at', '>=', $since)->orWhere('updated_at', '>=', $since)
        );
    }

    /**
     * Sends from before the window whose outcome arrived inside it.
     */
    private static function outcomesSince(Builder $deliveries, CarbonInterface $since): Builder
    {
        return $deliveries
            ->whereBetween('created_at', [$since->copy()->subDays(self::OUTCOME_LOOK_BACK_DAYS), $since])
            ->where('updated_at', '>=', $since)
            ->whereNotNull('message_id');
    }

    /**
     * @return iterable<int>
     */
    private function ids(Builder $query): iterable
    {
        foreach ($query->select('id')->cursor() as $row) {
            yield (int) $row->id;
        }
    }

    /**
     * @param iterable<int> $ids
     * @param Closure(list<int>): iterable<array<string, mixed>> $rows
     *
     * @return iterable<array<string, mixed>>
     */
    private function inChunks(iterable $ids, Closure $rows, int $size = self::CHUNK): iterable
    {
        $chunk = [];
        foreach ($ids as $id) {
            $chunk[] = (int) $id;

            if (count($chunk) >= $size) {
                yield from $rows($chunk);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield from $rows($chunk);
        }
    }
}
