<?php

declare(strict_types=1);

namespace Kanvas\Analytics\AiOperations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Analytics\Actions\BuildAssistedSalesAttributionAction;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityDefinition;
use Kanvas\Analytics\Reporting\LeadActivity\LeadActivityKindEnum;
use Kanvas\Analytics\Reporting\Services\ReportRefreshService;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Social\Enums\MessageChannelEnum;
use Kanvas\Social\MessagesTypes\Repositories\MessagesTypesRepository;

/**
 * The lead sets behind every number on the Sales AI Performance dashboard, so the overview and its
 * drill-down count the same leads. Every set is a read of the lead activity table
 * (LeadActivityRows writes it, and holds the rules for which lead a message belongs to), so a
 * number is as current as the table's last fill.
 *
 * A lead is worked when the AI sent it at least one message in the range that did not end in a
 * terminal failure (failed, or a bounce). Test leads, and leads outside the owner / source filter,
 * are never in any set.
 */
final class AiOperationsCohorts
{
    public const string LEDGER_STARTS = '2026-10-13';

    private const int CHUNK = 2000;

    private const array LEAD_FACTS = ['lead_id', 'lead_created_at', 'owner_id', 'source_id', 'people_id'];

    /** @var array<int, object> lead id => what its rows copied from it */
    private array $leads = [];

    /** @var array<int, Carbon>|null */
    private ?array $worked = null;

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

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function range(): array
    {
        return [$this->request->from->copy()->utc(), $this->request->to->copy()->utc()];
    }

    /**
     * When the table was last filled: the numbers are as of then, not now.
     */
    public function asOf(): Carbon
    {
        return new ReportRefreshService()->filledAt(new LeadActivityDefinition(), $this->app, $this->company)
            ?? Carbon::now();
    }

    public function isNew(int $leadId): bool
    {
        $createdAt = $this->leads[$leadId]->lead_created_at ?? null;

        return $createdAt !== null && Carbon::parse($createdAt)->between(...$this->range());
    }

    public function ownerOf(int $leadId): int
    {
        return (int) ($this->leads[$leadId]->owner_id ?? 0);
    }

    public function sourceOf(int $leadId): int
    {
        return (int) ($this->leads[$leadId]->source_id ?? 0);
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
     * Every AI send in the range on a lead in scope, terminal failures included. The email outcomes
     * are over the emails the delivery ledger recorded.
     *
     * @return array<string, int> total, email, bounced, and email_recorded / _delivered / _opened / _bounced
     */
    public function sendTotals(): array
    {
        $totals = $this->inRange(LeadActivityKindEnum::AI_MESSAGE)
            ->selectRaw("COUNT(*) as total, SUM(channel = 'email') as email, SUM(bounced) as bounced")
            ->selectRaw("SUM(channel = 'email' AND recorded) as email_recorded")
            ->selectRaw("SUM(channel = 'email' AND recorded AND delivered) as email_delivered")
            ->selectRaw("SUM(channel = 'email' AND recorded AND opened) as email_opened")
            ->selectRaw("SUM(channel = 'email' AND recorded AND bounced) as email_bounced")
            ->first();

        return array_map('intval', (array) $totals);
    }

    /**
     * Every lead an AI send reached, terminal failures included, at its first send.
     *
     * @return array<int, array{at: Carbon, bounced: bool}>
     */
    public function sentTo(): array
    {
        $sends = $this->inRange(LeadActivityKindEnum::AI_MESSAGE);

        $sentTo = [];
        foreach ($this->firstPerLead($sends, 'MAX(bounced) as bounced') as $row) {
            $sentTo[(int) $row->lead_id] = ['at' => Carbon::parse($row->first_at), 'bounced' => (bool) $row->bounced];
        }

        return $sentTo;
    }

    /**
     * @return array<int, Carbon> lead id => first accepted AI send in the range
     */
    public function worked(): array
    {
        if ($this->worked !== null) {
            return $this->worked;
        }

        $accepted = $this->inRange(LeadActivityKindEnum::AI_MESSAGE)->where('failed', 0)->where('bounced', 0);

        $this->worked = [];
        foreach ($this->firstPerLead($accepted) as $row) {
            $this->worked[(int) $row->lead_id] = Carbon::parse($row->first_at);
        }

        return $this->worked;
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

        $replies = $this->inRange(LeadActivityKindEnum::CUSTOMER_REPLY)
            ->orderBy('occurred_at')
            ->orderBy('activity_id')
            ->get(['lead_id', 'occurred_at', 'channel', 'during_hours']);

        $optedOut = array_flip($this->optedOutPeople(
            array_map(fn (int $id): int => (int) $this->leads[$id]->people_id, array_keys($worked))
        ));
        $engaged = [];

        foreach ($replies as $reply) {
            $leadId = (int) $reply->lead_id;
            $at = Carbon::parse($reply->occurred_at);

            if (! isset($worked[$leadId])
                || isset($engaged[$leadId])
                || $at->lte($worked[$leadId])
                || isset($optedOut[(int) $this->leads[$leadId]->people_id])) {
                continue;
            }

            $engaged[$leadId] = [
                'at' => $at,
                'channel' => (string) $reply->channel,
                'during_hours' => self::flag($reply->during_hours),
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
        $firsts = $this->inRange(LeadActivityKindEnum::HANDOFF)
            ->where('handoff_sequence', 1)
            ->get([...self::LEAD_FACTS, 'occurred_at', 'handoff_type', 'reason', 'summary', 'assigned_users_id']);
        $this->remember($firsts);

        $sent = [];
        foreach ($firsts->pluck('lead_id')->chunk(self::CHUNK) as $chunk) {
            $sent += $this->rows(LeadActivityKindEnum::HANDOFF)
                ->whereIn('lead_id', $chunk->all())
                ->groupBy('lead_id')
                ->selectRaw('lead_id, COUNT(*) as sent')
                ->pluck('sent', 'lead_id')
                ->all();
        }

        $handoffs = [];
        foreach ($firsts as $first) {
            $handoffs[(int) $first->lead_id] = [
                'at' => Carbon::parse($first->occurred_at),
                'handoff_type' => (string) $first->handoff_type,
                'notifications_sent' => (int) ($sent[$first->lead_id] ?? 1),
                'reason' => $first->reason,
                'summary' => $first->summary,
                'assigned_users_id' => $first->assigned_users_id !== null ? (int) $first->assigned_users_id : null,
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
        $bookings = $this->inRange(LeadActivityKindEnum::AI_APPOINTMENT)
            ->get([...self::LEAD_FACTS, 'occurred_at', 'during_hours']);
        $this->remember($bookings);

        return $bookings->map(fn (object $booking): array => [
            'lead_id' => (int) $booking->lead_id,
            'at' => Carbon::parse($booking->occurred_at),
            'during_hours' => self::flag($booking->during_hours),
        ])->all();
    }

    /**
     * @return array{leads: array<int, Carbon>, note: ?string} sold leads the AI talked to during their life => closed_at
     */
    public function assistedSales(): array
    {
        return [
            'leads' => $this->datedLeads(
                $this->inRange(LeadActivityKindEnum::LEAD_SOLD)->where('assisted_by_ai', 1)
            ),
            'note' => LeadStatus::soldIdsFor($this->app, $this->company) === []
                ? BuildAssistedSalesAttributionAction::NO_SOLD_STATUS
                : null,
        ];
    }

    /**
     * @return array<int, Carbon> lead id => created_at, for leads in scope created in the range
     */
    public function incoming(): array
    {
        return $this->datedLeads($this->inRange(LeadActivityKindEnum::LEAD_CREATED));
    }

    /**
     * @return array<int, Carbon>
     */
    public function testLeads(): array
    {
        return $this->datedLeads($this->inRange(LeadActivityKindEnum::LEAD_CREATED, test: true));
    }

    /**
     * The rep message columns, by the leaderboard's credit (RepCredit), so they are company-wide:
     * the owner and source filters do not narrow them.
     *
     * @return array<int, array{ai_sent: int, rep_sent: int, replies: int, median_response_seconds: ?int}>
     */
    public function repMessages(): array
    {
        $columns = [
            LeadActivityKindEnum::AI_MESSAGE->value => 'ai_sent',
            LeadActivityKindEnum::REP_MESSAGE->value => 'rep_sent',
            LeadActivityKindEnum::CUSTOMER_REPLY->value => 'replies',
        ];
        $messages = fn (): Builder => LeadActivityDefinition::query($this->app, $this->company)
            ->whereBetween('occurred_at', $this->range())
            ->whereIn('kind', array_keys($columns));

        $reps = [];
        $counts = $messages()
            ->whereNotNull('rep_id')
            ->groupBy('rep_id', 'kind')
            ->selectRaw('rep_id, kind, COUNT(*) as total')
            ->get();

        foreach ($counts as $count) {
            $reps[(int) $count->rep_id] ??= self::noMessages();
            $reps[(int) $count->rep_id][$columns[$count->kind]] = (int) $count->total;
        }

        $waits = $messages()
            ->whereNotNull('response_rep_id')
            ->get(['response_rep_id', 'response_seconds'])
            ->groupBy('response_rep_id');

        foreach ($waits as $repId => $answered) {
            $reps[(int) $repId] ??= self::noMessages();
            $reps[(int) $repId]['median_response_seconds'] = (int) round(
                (float) $answered->median('response_seconds')
            );
        }

        return $reps;
    }

    public function channelOf(int $messageTypeId): string
    {
        $this->emailTypeIds ??= array_map(
            'intval',
            MessagesTypesRepository::getCommunicationTypeIds($this->app, MessageChannelEnum::EMAIL)
        );

        return in_array($messageTypeId, $this->emailTypeIds, true) ? 'email' : 'messaging';
    }

    /**
     * Rows of one kind on the leads in scope. `is_test = 0` is also what leaves out a row with no lead.
     */
    private function rows(LeadActivityKindEnum $kind, bool $test = false): Builder
    {
        return LeadActivityDefinition::query($this->app, $this->company)
            ->where('kind', $kind->value)
            ->where('is_test', (int) $test)
            ->when($this->ownerId !== null, fn (Builder $q) => $q->where('owner_id', $this->ownerId))
            ->when($this->sourceId !== null, fn (Builder $q) => $q->where('source_id', $this->sourceId));
    }

    private function inRange(LeadActivityKindEnum $kind, bool $test = false): Builder
    {
        return $this->rows($kind, $test)->whereBetween('occurred_at', $this->range());
    }

    /**
     * @return iterable<object> one row per lead, with `first_at`
     */
    private function firstPerLead(Builder $rows, ?string $also = null): iterable
    {
        $perLead = $rows
            ->groupBy('lead_id')
            ->selectRaw('lead_id, MIN(occurred_at) as first_at, MIN(lead_created_at) as lead_created_at')
            ->selectRaw('MIN(owner_id) as owner_id, MIN(source_id) as source_id, MIN(people_id) as people_id')
            ->when($also !== null, fn (Builder $q) => $q->selectRaw((string) $also))
            ->get();
        $this->remember($perLead);

        return $perLead;
    }

    /**
     * @return array<int, Carbon> lead id => when
     */
    private function datedLeads(Builder $rows): array
    {
        $leads = $rows->get([...self::LEAD_FACTS, 'occurred_at']);
        $this->remember($leads);

        return $leads
            ->mapWithKeys(fn (object $row): array => [(int) $row->lead_id => Carbon::parse($row->occurred_at)])
            ->all();
    }

    /**
     * @param iterable<object> $rows
     */
    private function remember(iterable $rows): void
    {
        foreach ($rows as $row) {
            $this->leads[(int) $row->lead_id] ??= $row;
        }
    }

    /**
     * @return array{ai_sent: int, rep_sent: int, replies: int, median_response_seconds: ?int}
     */
    private static function noMessages(): array
    {
        return ['ai_sent' => 0, 'rep_sent' => 0, 'replies' => 0, 'median_response_seconds' => null];
    }

    private static function flag(mixed $value): ?bool
    {
        return $value !== null ? (bool) $value : null;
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
