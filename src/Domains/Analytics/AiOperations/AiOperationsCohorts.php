<?php

declare(strict_types=1);

namespace Kanvas\Analytics\AiOperations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\Actions\BuildAssistedSalesAttributionAction;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AttributionPopulationEnum;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadHandOffNotification;
use Kanvas\Social\Enums\MessageChannelEnum;
use Kanvas\Social\Messages\Enums\MessageSenderTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Repositories\MessagesTypesRepository;

/**
 * The lead sets behind every number on the Sales AI Performance dashboard, so the overview and its
 * drill-down count the same leads. Leads live on `crm`, messages on `social`, sends on `workflow`
 * and events on `event`: every set is reads folded in PHP, never a cross-connection join.
 *
 * A lead is worked when the AI sent it at least one message in the range that did not end in a
 * terminal failure (failed, or a bounce) by now. An AI message reaches its lead through the
 * `app_module_message` row that names it, or else through the person, where the person's lead
 * open at the send wins. Test leads, and leads outside the owner / source filter, are never in any
 * set. Past instants are judged against the company's current business hours.
 */
final class AiOperationsCohorts
{
    public const string LEDGER_STARTS = '2026-10-13';

    private const int CHUNK = 2000;

    /** @var array<int, Lead> */
    private array $leads = [];

    /** @var list<array{message_id: int, lead_id: int, channel: string, at: Carbon}>|null */
    private ?array $sends = null;

    /** @var array<int, array{status: string, delivered: bool, opened: bool, bounced: bool}>|null */
    private ?array $deliveries = null;

    private ?BusinessHours $hours = null;

    /** @var list<int>|null */
    private ?array $emailTypeIds = null;

    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly AnalyticsRequest $request,
        public readonly ?int $ownerId = null,
        public readonly ?int $sourceId = null,
    ) {
    }

    public function leadScope(): Builder
    {
        return $this->filteredLeads()->notTest();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function range(): array
    {
        return [$this->request->from->copy()->utc(), $this->request->to->copy()->utc()];
    }

    public function lead(int $id): ?Lead
    {
        return $this->leads[$id] ?? null;
    }

    public function isNew(int $leadId): bool
    {
        $createdAt = $this->lead($leadId)?->created_at;

        return $createdAt !== null && $createdAt->between(...$this->range());
    }

    public function businessHours(): ?BusinessHours
    {
        $this->hours ??= new BusinessHours($this->company, $this->request->timezone);

        return $this->hours->hasSchedule() ? $this->hours : null;
    }

    /**
     * The day `events.booked_by_ai` and the handoff reason columns went live; set at release.
     */
    public static function recordingStarts(): string
    {
        return (string) config('kanvas.ai_operations.recorded_from');
    }

    public function startsBefore(string $date): bool
    {
        return $this->request->from->copy()->utc()->lt(Carbon::parse($date, 'UTC'));
    }

    public function endsBefore(string $date): bool
    {
        return $this->request->to->copy()->utc()->lt(Carbon::parse($date, 'UTC'));
    }

    /**
     * Every AI send in the range on a lead in scope, terminal failures included.
     *
     * @return list<array{message_id: int, lead_id: int, channel: string, at: Carbon}>
     */
    public function sends(): array
    {
        if ($this->sends !== null) {
            return $this->sends;
        }

        $messages = $this->communicationMessages(MessageSenderTypeEnum::AGENT)
            ->get(['messages.id', 'messages.people_id', 'messages.message_types_id', 'messages.created_at']);

        $byId = $messages->keyBy('id');
        $this->sends = [];
        foreach ($this->resolveLeads($messages) as $messageId => $leadId) {
            $message = $byId[$messageId];
            $this->sends[] = [
                'message_id' => (int) $messageId,
                'lead_id' => $leadId,
                'channel' => $this->channelOf((int) $message->message_types_id),
                'at' => Carbon::parse((string) $message->created_at),
            ];
        }

        return $this->sends;
    }

    /**
     * The ledger's word on each AI send that went through it, keyed by message id.
     *
     * @return array<int, array{status: string, delivered: bool, opened: bool, bounced: bool}>
     */
    public function deliveries(): array
    {
        if ($this->deliveries !== null) {
            return $this->deliveries;
        }

        $this->deliveries = [];
        foreach (array_chunk(array_column($this->sends(), 'message_id'), self::CHUNK) as $chunk) {
            $rows = Delivery::query()
                ->where('apps_id', $this->app->getId())
                ->where('companies_id', $this->company->getId())
                ->where('is_deleted', 0)
                // No index on message_id: the tenant + created_at index narrows it first. A retried
                // delivery keeps its first created_at while its message is dated on the retry.
                // shortcut: a retry over 30 days late loses its outcome; index message_id if that matters.
                ->whereBetween('created_at', [
                    $this->range()[0]->copy()->subDays(30),
                    $this->range()[1]->copy()->addDay(),
                ])
                ->whereIn('message_id', $chunk)
                ->get(['message_id', 'status', 'delivered_at', 'opened_at', 'bounced_at']);

            foreach ($rows as $row) {
                $status = $row->status;
                $this->deliveries[(int) $row->message_id] = [
                    'status' => (string) $status?->value,
                    'delivered' => $row->delivered_at !== null
                        || in_array($status, [DeliveryStatusEnum::DELIVERED, DeliveryStatusEnum::READ], true),
                    'opened' => $row->opened_at !== null || $status === DeliveryStatusEnum::READ,
                    'bounced' => $row->bounced_at !== null,
                ];
            }
        }

        return $this->deliveries;
    }

    public function isTerminal(int $messageId): bool
    {
        $delivery = $this->deliveries()[$messageId] ?? null;

        return $delivery !== null
            && ($delivery['bounced'] || $delivery['status'] === DeliveryStatusEnum::FAILED->value);
    }

    /**
     * @return array<int, Carbon> lead id => first accepted AI send in the range
     */
    public function worked(): array
    {
        $worked = [];
        foreach ($this->sends() as $send) {
            if ($this->isTerminal($send['message_id'])) {
                continue;
            }

            $current = $worked[$send['lead_id']] ?? null;
            if ($current === null || $send['at']->lt($current)) {
                $worked[$send['lead_id']] = $send['at'];
            }
        }

        return $worked;
    }

    /**
     * @return array<int, Carbon> lead id => first bounced AI send
     */
    public function bounced(): array
    {
        $bounced = [];
        foreach ($this->sends() as $send) {
            if (($this->deliveries()[$send['message_id']]['bounced'] ?? false) && ! isset($bounced[$send['lead_id']])) {
                $bounced[$send['lead_id']] = $send['at'];
            }
        }

        return $bounced;
    }

    /**
     * A worked lead whose customer answered in the range after the lead's first AI send. The first
     * such answer decides the channel and the hours bucket. A person who opted out on any address is
     * left out, whenever they did it.
     *
     * shortcut: the opt-out is read as it stands now, not as of the cutoff; read `do_not_contact_at`
     * when a dashboard needs historical ranges to stay fixed.
     *
     * @return array<int, array{at: Carbon, channel: string, during_hours: bool|null}>
     */
    public function engaged(): array
    {
        $worked = $this->worked();
        if ($worked === []) {
            return [];
        }

        $replies = $this->communicationMessages(MessageSenderTypeEnum::CONTACT)
            ->get(['messages.id', 'messages.people_id', 'messages.message_types_id', 'messages.created_at'])
            ->sortBy('created_at');

        $optedOut = array_flip($this->optedOutPeople(
            array_map(fn (int $id) => (int) $this->lead($id)?->people_id, array_keys($worked))
        ));
        $hours = $this->businessHours();
        $engaged = [];

        $byId = $replies->keyBy('id');
        foreach ($this->resolveLeads($replies, array_keys($worked)) as $messageId => $leadId) {
            $reply = $byId[$messageId];
            $at = Carbon::parse((string) $reply->created_at);

            if (isset($engaged[$leadId])
                || $at->lte($worked[$leadId])
                || isset($optedOut[(int) $this->lead($leadId)?->people_id])) {
                continue;
            }

            $engaged[$leadId] = [
                'at' => $at,
                'channel' => $this->channelOf((int) $reply->message_types_id),
                'during_hours' => $hours?->isOpenAt($at),
            ];
        }

        return $engaged;
    }

    /**
     * One row per lead whose first-ever handoff notification falls in the range; a resend of an
     * older handoff adds nothing. A lead whose first handoff predates the claim rows starts at
     * sequence 2 on its first resend: its handoff date is unknown, so it is left out.
     *
     * @return array<int, array{at: Carbon, handoff_type: string, notifications_sent: int, reason: ?string, summary: ?string, assigned_users_id: ?int}>
     */
    public function handoffs(): array
    {
        $firsts = LeadHandOffNotification::query()
            ->where('apps_id', $this->app->getId())
            ->where('companies_id', $this->company->getId())
            ->whereIn('leads_id', $this->leadScope()->select('leads.id'))
            ->groupBy('leads_id')
            ->havingBetween('first_at', $this->range())
            ->havingRaw('MIN(sequence) = 1')
            ->get(['leads_id', DB::raw('MIN(created_at) as first_at'), DB::raw('COUNT(*) as sent')]);

        if ($firsts->isEmpty()) {
            return [];
        }

        $rows = LeadHandOffNotification::query()
            ->whereIn('leads_id', $firsts->pluck('leads_id')->all())
            ->orderBy('sequence')
            ->get()
            ->unique('leads_id')
            ->keyBy('leads_id');

        $this->loadLeads($firsts->pluck('leads_id')->map(fn ($id) => (int) $id)->all());

        $handoffs = [];
        foreach ($firsts as $first) {
            $row = $rows[$first->leads_id];
            $handoffs[(int) $first->leads_id] = [
                'at' => Carbon::parse((string) $first->first_at),
                'handoff_type' => (string) $row->handoff_type,
                'notifications_sent' => (int) $first->sent,
                'reason' => $row->reason,
                'summary' => $row->summary,
                'assigned_users_id' => $row->assigned_users_id !== null ? (int) $row->assigned_users_id : null,
            ];
        }

        return $handoffs;
    }

    /**
     * Events the AI booked for a lead in scope, created in the range. A move keeps the booking it
     * moved, so it is still one appointment.
     *
     * @return list<array{lead_id: int, at: Carbon, during_hours: bool|null}>
     */
    public function aiAppointments(): array
    {
        $events = Event::query()
            ->where('apps_id', $this->app->getId())
            ->where('companies_id', $this->company->getId())
            ->where('is_deleted', 0)
            ->where('booked_by_ai', true)
            ->where('resources_type', Lead::class)
            ->whereBetween('created_at', $this->range())
            ->get(['id', 'resources_id', 'created_at']);

        $inScope = array_flip($this->loadLeads($events->pluck('resources_id')->map(fn ($id) => (int) $id)->all()));
        $hours = $this->businessHours();
        $appointments = [];

        foreach ($events as $event) {
            if (! isset($inScope[(int) $event->resources_id])) {
                continue;
            }

            $at = Carbon::parse((string) $event->created_at);
            $appointments[] = [
                'lead_id' => (int) $event->resources_id,
                'at' => $at,
                'during_hours' => $hours?->isOpenAt($at),
            ];
        }

        return $appointments;
    }

    /**
     * @return array{leads: array<int, Carbon>, note: ?string} sold leads the AI talked to during their life => closed_at
     */
    public function assistedSales(): array
    {
        $result = new BuildAssistedSalesAttributionAction(
            app: $this->app,
            company: $this->company,
            request: $this->request,
            population: AttributionPopulationEnum::SOLD,
            rowsPerPage: PHP_INT_MAX,
        )->execute();

        $assisted = array_filter($result['lead_rows'], static fn (array $row): bool => $row['assisted_by_ai']);
        $inScope = array_flip(
            $this->loadLeads(array_map(static fn (array $row): int => (int) $row['lead_id'], $assisted))
        );
        $leads = [];

        foreach ($assisted as $row) {
            if (isset($inScope[(int) $row['lead_id']])) {
                $leads[(int) $row['lead_id']] = $this->lead((int) $row['lead_id'])?->closed_at ?? Carbon::now();
            }
        }

        return ['leads' => $leads, 'note' => $result['note']];
    }

    /**
     * @return array<int, Carbon> lead id => created_at, for leads in scope created in the range
     */
    public function incoming(): array
    {
        return $this->createdInRange($this->leadScope());
    }

    /**
     * @return array<int, Carbon>
     */
    public function testLeads(): array
    {
        return $this->createdInRange($this->filteredLeads()->where('leads.is_test', true));
    }

    /**
     * Loads the leads among these ids that are in scope, and returns their ids.
     *
     * @param array<int, int> $ids
     * @return list<int>
     */
    public function loadLeads(array $ids): array
    {
        $missing = array_values(array_diff(array_unique($ids), array_keys($this->leads)));

        foreach (array_chunk($missing, self::CHUNK) as $chunk) {
            $this->leadScope()
                ->whereIn('leads.id', $chunk)
                ->with(['source'])
                ->get(['id', 'people_id', 'title', 'leads_owner_id', 'leads_sources_id', 'created_at', 'closed_at'])
                ->each(function (Lead $lead): void {
                    $this->leads[(int) $lead->getId()] = $lead;
                });
        }

        return array_values(array_filter(array_unique($ids), fn (int $id): bool => isset($this->leads[$id])));
    }

    public function channelOf(int $messageTypeId): string
    {
        $this->emailTypeIds ??= array_map(
            'intval',
            MessagesTypesRepository::getCommunicationTypeIds($this->app, MessageChannelEnum::EMAIL)
        );

        return in_array($messageTypeId, $this->emailTypeIds, true) ? 'email' : 'messaging';
    }

    private function tenantLeads(): Builder
    {
        return Lead::query()
            ->fromApp($this->app)
            // The id: a model under an app key with no branch widens to every company.
            ->fromCompany($this->company->getId())
            ->notDeleted();
    }

    private function filteredLeads(): Builder
    {
        return $this->tenantLeads()
            ->when($this->ownerId !== null, fn (Builder $q) => $q->where('leads.leads_owner_id', $this->ownerId))
            ->when($this->sourceId !== null, fn (Builder $q) => $q->where('leads.leads_sources_id', $this->sourceId));
    }

    /**
     * @return array<int, Carbon>
     */
    private function createdInRange(Builder $query): array
    {
        return $query
            ->whereBetween('leads.created_at', $this->range())
            ->pluck('leads.created_at', 'leads.id')
            ->mapWithKeys(fn ($at, $id) => [(int) $id => Carbon::parse((string) $at)])
            ->all();
    }

    private function communicationMessages(MessageSenderTypeEnum $senderType): Builder
    {
        $typeIds = MessagesTypesRepository::getCommunicationTypeIds($this->app);

        return Message::query()
            ->where('messages.apps_id', $this->app->getId())
            ->where('messages.companies_id', $this->company->getId())
            ->where('messages.is_deleted', 0)
            ->notLocked()
            ->where('messages.sender_type', $senderType->value)
            ->whereIn('messages.message_types_id', $typeIds === [] ? [0] : $typeIds)
            ->whereBetween('messages.created_at', $this->range());
    }

    /**
     * Message id => lead id, for messages that reach a lead in scope. The `app_module_message` row
     * wins; a message with none goes to its person's lead that was open at the time (the newest one
     * created by then, else the oldest).
     *
     * @param Collection<int, Message> $messages
     * @param list<int>|null $onlyLeads keep only messages that land on these leads (already loaded)
     * @return array<int, int>
     */
    private function resolveLeads(Collection $messages, ?array $onlyLeads = null): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $linked = [];
        foreach ($messages->pluck('id')->chunk(self::CHUNK) as $chunk) {
            DB::connection(new Message()->getConnectionName())
                ->table('app_module_message')
                ->where('system_modules', Lead::class)
                ->whereIn('message_id', $chunk->all())
                ->orderBy('id')
                ->get(['message_id', 'entity_id'])
                ->each(function (object $row) use (&$linked): void {
                    $linked[(int) $row->message_id] ??= (int) $row->entity_id;
                });
        }

        $peopleIds = $messages->whereNotIn('id', array_keys($linked))->pluck('people_id')->filter()->unique()->all();
        $leadsByPerson = [];
        // Pick the person's lead among all of the company's, then apply the filters to the pick: a
        // filter applied first would hand a test or other-owner lead's activity to a sibling lead.
        foreach (array_chunk(array_values($peopleIds), self::CHUNK) as $chunk) {
            $this->tenantLeads()
                ->whereIn('leads.people_id', $chunk)
                ->orderBy('leads.created_at')
                ->get(['id', 'people_id', 'created_at'])
                ->each(function (Lead $lead) use (&$leadsByPerson): void {
                    $leadsByPerson[(int) $lead->people_id][] = $lead;
                });
        }

        $candidates = array_values(array_unique([
            ...array_values($linked),
            ...array_map(
                static fn (Lead $lead): int => (int) $lead->getId(),
                array_merge([], ...array_values($leadsByPerson))
            ),
        ]));
        $inScope = array_flip($onlyLeads ?? $this->loadLeads($candidates));
        $resolved = [];

        foreach ($messages as $message) {
            $leadId = $linked[(int) $message->id] ?? $this->personsLeadAt(
                $leadsByPerson[(int) $message->people_id] ?? [],
                Carbon::parse((string) $message->created_at)
            );

            if ($leadId !== null && isset($inScope[$leadId])) {
                $resolved[(int) $message->id] = $leadId;
            }
        }

        return $resolved;
    }

    /**
     * @param list<Lead> $leads oldest first
     */
    private function personsLeadAt(array $leads, Carbon $at): ?int
    {
        $chosen = $leads[0] ?? null;
        foreach ($leads as $lead) {
            if ($lead->created_at !== null && $lead->created_at->lte($at)) {
                $chosen = $lead;
            }
        }

        return $chosen !== null ? (int) $chosen->getId() : null;
    }

    /**
     * @param array<int, int> $peopleIds
     * @return list<int>
     */
    private function optedOutPeople(array $peopleIds): array
    {
        $optedOut = [];
        foreach (array_chunk(array_values(array_unique(array_filter($peopleIds))), self::CHUNK) as $chunk) {
            $optedOut = [
                ...$optedOut,
                ...Contact::query()
                    ->whereIn('peoples_id', $chunk)
                    ->where('is_opt_out', 1)
                    ->distinct()
                    ->pluck('peoples_id')
                    ->map(fn ($id) => (int) $id)
                    ->all(),
            ];
        }

        return $optedOut;
    }
}
