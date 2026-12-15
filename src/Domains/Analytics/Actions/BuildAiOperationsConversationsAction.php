<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Analytics\AiOperations\AiOperationsCohorts;
use Kanvas\Analytics\Enums\AiOperationsMetricEnum;
use Kanvas\Analytics\Enums\AiOperationsSegmentEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Repositories\MessagesTypesRepository;

/**
 * The leads behind one dashboard number, as inbox rows: newest cohort activity first, each with the
 * lead's last message. The lead sets are the overview's own (AiOperationsCohorts), so a drill-down
 * always lists exactly the leads its number counted.
 */
class BuildAiOperationsConversationsAction
{
    public function __construct(
        protected readonly AiOperationsCohorts $cohorts,
        protected readonly AiOperationsMetricEnum $metric,
        protected readonly ?AiOperationsSegmentEnum $segment = null,
        protected readonly ?string $search = null,
        protected readonly int $perPage = 15,
        protected readonly int $page = 1,
    ) {
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int, current_page: int, per_page: int, last_page: int}
     */
    public function execute(): array
    {
        $this->validateSegment();
        $activity = $this->searched($this->segmented($this->cohort()));
        arsort($activity);

        $perPage = max(1, min(100, $this->perPage));
        $page = max(1, $this->page);
        $pageIds = array_slice(array_keys($activity), ($page - 1) * $perPage, $perPage);

        $leads = Lead::query()
            ->whereIn('id', $pageIds === [] ? [0] : $pageIds)
            ->with(['owner', 'source'])
            ->get()
            ->keyBy('id');
        $lastMessages = $this->lastMessages($leads->all());

        $rows = [];
        foreach ($pageIds as $leadId) {
            $lead = $leads[$leadId] ?? null;
            if ($lead === null) {
                continue;
            }

            $rows[] = [
                'lead' => $lead,
                'owner' => $lead->owner,
                'source' => $lead->source,
                'activity_at' => Carbon::createFromTimestamp($activity[$leadId]),
                'last_message' => $lastMessages[$leadId] ?? null,
            ];
        }

        return [
            'data' => $rows,
            'total' => count($activity),
            'current_page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil(count($activity) / $perPage)),
        ];
    }

    /**
     * @return array<int, array{at: Carbon, attributes: array<string, mixed>}> lead id => when, and what the segments read
     */
    private function cohort(): array
    {
        $c = $this->cohorts;

        $rows = match ($this->metric) {
            AiOperationsMetricEnum::LEADS_WORKED => array_map(
                static fn (Carbon $at): array => ['at' => $at, 'attributes' => []],
                $c->worked()
            ),
            AiOperationsMetricEnum::MESSAGES_SENT => $this->messagesSent(),
            AiOperationsMetricEnum::NEW_ENGAGED, AiOperationsMetricEnum::EXISTING_ENGAGED => array_filter(
                array_map(static fn (array $row): array => ['at' => $row['at'], 'attributes' => $row], $c->engaged()),
                fn (int $leadId): bool => $c->isNew($leadId)
                    === ($this->metric === AiOperationsMetricEnum::NEW_ENGAGED),
                ARRAY_FILTER_USE_KEY
            ),
            AiOperationsMetricEnum::AI_APPOINTMENTS => $this->appointments(),
            AiOperationsMetricEnum::HANDOFFS => array_map(
                static fn (array $row): array => ['at' => $row['at'], 'attributes' => $row],
                $c->handoffs()
            ),
            AiOperationsMetricEnum::ASSISTED_SALES => array_map(
                static fn (Carbon $at): array => ['at' => $at, 'attributes' => []],
                $c->assistedSales()['leads']
            ),
            AiOperationsMetricEnum::TEST_LEADS => array_map(
                static fn (Carbon $at): array => ['at' => $at, 'attributes' => []],
                $c->testLeads()
            ),
        };

        if ($this->metric !== AiOperationsMetricEnum::TEST_LEADS) {
            $c->loadLeads(array_keys($rows));
        }

        return $rows;
    }

    private function validateSegment(): void
    {
        if ($this->segment === null) {
            return;
        }

        if (! $this->segment->appliesTo($this->metric)) {
            throw new ValidationException(
                'Segment ' . $this->segment->name . ' does not apply to ' . $this->metric->name . '.'
            );
        }

        $hoursSegments = [AiOperationsSegmentEnum::DURING_HOURS, AiOperationsSegmentEnum::AFTER_HOURS];
        if (in_array($this->segment, $hoursSegments, true) && $this->cohorts->businessHours() === null) {
            throw new ValidationException(BuildAiOperationsOverviewAction::NO_SCHEDULE);
        }
    }

    /**
     * @param array<int, array{at: Carbon, attributes: array<string, mixed>}> $rows
     * @return array<int, array{at: Carbon, attributes: array<string, mixed>}>
     */
    private function segmented(array $rows): array
    {
        if ($this->segment === null) {
            return $rows;
        }

        $c = $this->cohorts;

        return array_filter($rows, fn (array $row, int $leadId): bool => match ($this->segment) {
            AiOperationsSegmentEnum::NEW => $c->isNew($leadId),
            AiOperationsSegmentEnum::EXISTING => ! $c->isNew($leadId),
            AiOperationsSegmentEnum::BOUNCED => (bool) ($row['attributes']['bounced'] ?? false),
            AiOperationsSegmentEnum::DURING_HOURS => ($row['attributes']['during_hours'] ?? null) === true,
            AiOperationsSegmentEnum::AFTER_HOURS => ($row['attributes']['during_hours'] ?? null) === false,
            AiOperationsSegmentEnum::EMAIL => ($row['attributes']['channel'] ?? null) === 'email',
            AiOperationsSegmentEnum::MESSAGING => ($row['attributes']['channel'] ?? null) === 'messaging',
            AiOperationsSegmentEnum::UNASSIGNED_OWNER => (int) $c->lead($leadId)?->leads_owner_id === 0,
            AiOperationsSegmentEnum::UNASSIGNED_SOURCE => (int) $c->lead($leadId)?->leads_sources_id === 0,
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param array<int, array{at: Carbon, attributes: array<string, mixed>}> $rows
     * @return array<int, int> lead id => activity timestamp
     */
    private function searched(array $rows): array
    {
        $term = trim((string) $this->search);

        if ($term !== '' && $rows !== []) {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $matches = Lead::query()
                ->whereIn('id', array_keys($rows))
                ->where(fn (Builder $q) => $q
                    ->where('title', 'like', $like)
                    ->orWhereHas(
                        'people',
                        fn (Builder $people) => $people
                            ->where('name', 'like', $like)
                            ->orWhere('firstname', 'like', $like)
                            ->orWhere('lastname', 'like', $like)
                            ->orWhereHas('contacts', fn (Builder $contacts) => $contacts->where('value', 'like', $like))
                    ))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $rows = array_intersect_key($rows, array_flip($matches));
        }

        return array_map(static fn (array $row): int => $row['at']->getTimestamp(), $rows);
    }

    /**
     * Every lead an AI send reached, terminal failures included, at its first send.
     *
     * @return array<int, array{at: Carbon, attributes: array<string, mixed>}>
     */
    private function messagesSent(): array
    {
        $bounced = $this->cohorts->bounced();
        $rows = [];

        foreach ($this->cohorts->sends() as $send) {
            $leadId = $send['lead_id'];
            if (! isset($rows[$leadId]) || $send['at']->lt($rows[$leadId]['at'])) {
                $rows[$leadId] = ['at' => $send['at'], 'attributes' => ['bounced' => isset($bounced[$leadId])]];
            }
        }

        return $rows;
    }

    /**
     * The hours segment is applied to each booking before keeping the newest per lead: a lead with a
     * daytime and an evening booking belongs to both splits, as the overview counts it.
     *
     * @return array<int, array{at: Carbon, attributes: array<string, mixed>}> lead id => newest AI booking
     */
    private function appointments(): array
    {
        $wantDuring = match ($this->segment) {
            AiOperationsSegmentEnum::DURING_HOURS => true,
            AiOperationsSegmentEnum::AFTER_HOURS => false,
            default => null,
        };
        $rows = [];
        foreach ($this->cohorts->aiAppointments() as $appointment) {
            if ($wantDuring !== null && $appointment['during_hours'] !== $wantDuring) {
                continue;
            }

            $leadId = $appointment['lead_id'];
            if (! isset($rows[$leadId]) || $appointment['at']->gt($rows[$leadId]['at'])) {
                $rows[$leadId] = ['at' => $appointment['at'], 'attributes' => $appointment];
            }
        }

        return $rows;
    }

    /**
     * The newest communication message on each lead, through the lead link or the lead's person.
     * Message ids grow with time, so the larger id of the two paths is the newer message.
     *
     * @param array<int, Lead> $leads
     * @return array<int, array{id: int, text: string, channel: string, sender_type: ?string, created_at: Carbon}>
     */
    private function lastMessages(array $leads): array
    {
        if ($leads === []) {
            return [];
        }

        $c = $this->cohorts;
        $typeIds = MessagesTypesRepository::getCommunicationTypeIds($c->app);
        $base = fn () => Message::query()
            ->where('messages.apps_id', $c->app->getId())
            ->where('messages.companies_id', $c->company->getId())
            ->where('messages.is_deleted', 0)
            ->whereIn('messages.message_types_id', $typeIds === [] ? [0] : $typeIds);

        $byLead = $base()
            ->join('app_module_message', 'app_module_message.message_id', '=', 'messages.id')
            ->where('app_module_message.system_modules', Lead::class)
            ->whereIn('app_module_message.entity_id', array_keys($leads))
            ->groupBy('app_module_message.entity_id')
            ->selectRaw('app_module_message.entity_id as lead_id, MAX(messages.id) as last_id')
            ->pluck('last_id', 'lead_id')
            ->all();

        $peopleIds = array_values(array_filter(array_map(
            static fn (Lead $lead): int => (int) $lead->people_id,
            $leads
        )));
        // A message linked to a lead belongs to that lead only, never to its person's other leads.
        $byPerson = $peopleIds === [] ? [] : $base()
            ->whereIn('messages.people_id', $peopleIds)
            ->whereNotExists(
                fn ($q) => $q->select(DB::raw(1))
                    ->from('app_module_message')
                    ->whereColumn('app_module_message.message_id', 'messages.id')
                    ->where('app_module_message.system_modules', Lead::class)
            )
            ->groupBy('messages.people_id')
            ->selectRaw('messages.people_id as person_id, MAX(messages.id) as last_id')
            ->pluck('last_id', 'person_id')
            ->all();

        $newest = [];
        foreach ($leads as $leadId => $lead) {
            $id = max((int) ($byLead[$leadId] ?? 0), (int) ($byPerson[(int) $lead->people_id] ?? 0));
            if ($id > 0) {
                $newest[$leadId] = $id;
            }
        }

        $messages = Message::query()->whereIn('id', $newest === [] ? [0] : array_values($newest))->get()->keyBy('id');
        $rows = [];

        foreach ($newest as $leadId => $messageId) {
            $message = $messages[$messageId] ?? null;
            if ($message === null) {
                continue;
            }

            $rows[$leadId] = [
                'id' => (int) $message->getId(),
                'text' => $message->contentText(),
                'channel' => $c->channelOf((int) $message->message_types_id),
                'sender_type' => $message->sender_type,
                'created_at' => Carbon::parse((string) $message->created_at),
            ];
        }

        return $rows;
    }
}
