<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Actions;

use Baka\Support\Number;
use Illuminate\Support\Carbon;
use Kanvas\Analytics\AiOperations\AiOperationsCohorts;
use Kanvas\Users\Models\Users;

/**
 * Every Sales AI Performance number for one range, in dashboard order. A number the backend cannot
 * produce yet is `['value' => null, 'reason' => ...]`, never a 0 that reads as "none happened".
 */
class BuildAiOperationsOverviewAction
{
    public const string NOT_RECORDED_OUTCOME = 'Whether a handoff was worked is not recorded yet.';
    public const string NOT_RECORDED_PHONE = 'Call requests and acquired phone numbers are not recorded on a handoff yet.';
    public const string NOT_RECORDED_GROSS = 'Sale gross is not recorded on a lead yet.';
    public const string NO_SCHEDULE = 'The company has no business hours set, so the hours split is unknown.';

    public function __construct(
        protected readonly AiOperationsCohorts $cohorts,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $c = $this->cohorts;
        $worked = $c->worked();
        $engaged = $c->engaged();
        $handoffs = $c->handoffs();
        $appointments = $c->aiAppointments();
        $assisted = $c->assistedSales();

        $newWorked = array_filter(array_keys($worked), fn (int $id): bool => $c->isNew($id));
        $existingWorked = array_diff(array_keys($worked), $newWorked);

        return [
            'from' => $c->request->from->copy()->setTimezone($c->request->timezone)->toDateString(),
            'to' => $c->request->to->copy()->setTimezone($c->request->timezone)->toDateString(),
            'timezone' => $c->request->timezone,
            'as_of' => Carbon::now(),
            'leads_worked' => [
                'total' => count($worked),
                'new' => count($newWorked),
                'existing' => count($existingWorked),
            ],
            'messages_sent' => $this->messagesSent(),
            'email_delivery' => $this->emailDelivery(),
            'new_leads_engaged' => $this->engagement($newWorked, $engaged),
            'existing_leads_engaged' => $this->engagement($existingWorked, $engaged),
            'ai_appointments' => $this->appointments($appointments),
            'handoffs' => [
                'total' => count($handoffs),
                'by_type' => $this->countBy(array_column($handoffs, 'handoff_type')),
                'phone_call_requests' => self::unknown(self::NOT_RECORDED_PHONE),
                'acquired_phone_numbers' => self::unknown(self::NOT_RECORDED_PHONE),
                'awaiting_sales_response' => self::unknown(self::NOT_RECORDED_OUTCOME),
                'worked' => self::unknown(self::NOT_RECORDED_OUTCOME),
            ],
            'assisted_sales' => [
                'count' => count($assisted['leads']),
                'gross' => self::unknown(self::NOT_RECORDED_GROSS),
                'note' => $assisted['note'],
            ],
            'reps' => $this->reps($worked, $handoffs, $appointments),
            'by_source' => $this->bySource($worked, $engaged, $handoffs, $appointments),
            'test_and_unassigned' => [
                'test_leads' => count($c->testLeads()),
                'unassigned_owner' => count(array_filter(
                    array_keys($worked),
                    fn (int $id): bool => (int) $c->lead($id)?->leads_owner_id === 0
                )),
                'unassigned_source' => count(array_filter(
                    array_keys($worked),
                    fn (int $id): bool => (int) $c->lead($id)?->leads_sources_id === 0
                )),
            ],
            'caveats' => $this->caveats(),
        ];
    }

    /**
     * @return array{value: null, reason: string}
     */
    public static function unknown(string $reason): array
    {
        return ['value' => null, 'reason' => $reason];
    }

    /**
     * @return array<string, mixed>
     */
    private function messagesSent(): array
    {
        $sends = $this->cohorts->sends();
        $email = count(array_filter($sends, static fn (array $send): bool => $send['channel'] === 'email'));
        $bounced = count(array_filter(
            $sends,
            fn (array $send): bool => $this->cohorts->deliveries()[$send['message_id']]['bounced'] ?? false
        ));

        return [
            'total' => count($sends),
            'email' => $email,
            'messaging' => count($sends) - $email,
            'bounced' => $this->fromLedger($bounced),
        ];
    }

    /**
     * Over the AI emails the ledger recorded: an email sent around it has no outcome to count.
     *
     * @return array<string, mixed>
     */
    private function emailDelivery(): array
    {
        $emails = array_filter($this->cohorts->sends(), static fn (array $send): bool => $send['channel'] === 'email');
        $recorded = array_values(array_filter(array_map(
            fn (array $send): ?array => $this->cohorts->deliveries()[$send['message_id']] ?? null,
            $emails
        )));

        $delivered = count(array_filter($recorded, static fn (array $d): bool => $d['delivered']));
        $opened = count(array_filter($recorded, static fn (array $d): bool => $d['opened']));
        $bounced = count(array_filter($recorded, static fn (array $d): bool => $d['bounced']));
        $ledger = $this->fromLedger(0);
        $rate = static fn (?float $value): array => $ledger['value'] === null
            ? $ledger
            : ['value' => $value, 'reason' => $ledger['reason']];

        return [
            'sent' => count($emails),
            'delivered' => $this->fromLedger($delivered),
            'opened' => $this->fromLedger($opened),
            'bounced' => $this->fromLedger($bounced),
            'delivery_rate' => $rate(Number::ratio($delivered, count($recorded))),
            'open_rate' => $rate(Number::ratio($opened, $delivered)),
        ];
    }

    /**
     * @param array<int, int> $cohort lead ids
     * @param array<int, array{at: Carbon, channel: string, during_hours: bool|null}> $engaged
     * @return array<string, mixed>
     */
    private function engagement(array $cohort, array $engaged): array
    {
        $rows = array_intersect_key($engaged, array_flip($cohort));
        $email = count(array_filter($rows, static fn (array $row): bool => $row['channel'] === 'email'));

        return [
            'worked' => count($cohort),
            'engaged' => count($rows),
            'rate' => Number::ratio(count($rows), count($cohort)),
            ...$this->hoursSplit($rows),
            'email' => $email,
            'messaging' => count($rows) - $email,
        ];
    }

    /**
     * @param list<array{lead_id: int, at: Carbon, during_hours: bool|null}> $appointments
     * @return array<string, mixed>
     */
    private function appointments(array $appointments): array
    {
        if ($this->cohorts->endsBefore(AiOperationsCohorts::recordingStarts())) {
            $none = self::unknown('AI bookings are recorded from ' . AiOperationsCohorts::recordingStarts() . '.');

            return ['total' => $none, 'during_hours' => $none, 'after_hours' => $none];
        }

        $reason = $this->cohorts->startsBefore(AiOperationsCohorts::recordingStarts())
            ? 'Counted from ' . AiOperationsCohorts::recordingStarts() . '; earlier AI bookings were not recorded.'
            : null;

        $split = $this->hoursSplit($appointments);
        $partial = static fn (array $metric): array => $metric['value'] === null
            ? $metric
            : ['value' => $metric['value'], 'reason' => $reason];

        return [
            'total' => ['value' => count($appointments), 'reason' => $reason],
            'during_hours' => $partial($split['during_hours']),
            'after_hours' => $partial($split['after_hours']),
        ];
    }

    /**
     * @param array<int|string, array{during_hours: bool|null}> $rows
     * @return array{during_hours: array{value: int|null, reason: string|null}, after_hours: array{value: int|null, reason: string|null}}
     */
    private function hoursSplit(array $rows): array
    {
        if ($this->cohorts->businessHours() === null) {
            $unknown = self::unknown(self::NO_SCHEDULE);

            return ['during_hours' => $unknown, 'after_hours' => $unknown];
        }

        $during = count(array_filter($rows, static fn (array $row): bool => $row['during_hours'] === true));

        return [
            'during_hours' => ['value' => $during, 'reason' => null],
            'after_hours' => ['value' => count($rows) - $during, 'reason' => null],
        ];
    }

    /**
     * Message columns come from the engagement leaderboard, so they follow its attribution and
     * are not narrowed by a source filter.
     *
     * @param array<int, Carbon> $worked
     * @param array<int, array<string, mixed>> $handoffs
     * @param list<array{lead_id: int, at: Carbon, during_hours: bool|null}> $appointments
     * @return list<array<string, mixed>>
     */
    private function reps(array $worked, array $handoffs, array $appointments): array
    {
        $c = $this->cohorts;
        $ownerOf = fn (int $leadId): int => (int) $c->lead($leadId)?->leads_owner_id;

        $leaderboard = [];
        foreach (new BuildEngagementLeaderboardAction($c->app, $c->company, $c->request)->execute()['rows'] as $row) {
            $leaderboard[(int) $row['users_id']] = $row;
        }

        $byRep = [];
        $bump = function (int $userId, string $key) use (&$byRep): void {
            if ($userId > 0) {
                $byRep[$userId][$key] = ($byRep[$userId][$key] ?? 0) + 1;
            }
        };
        foreach (array_keys($worked) as $leadId) {
            $bump($ownerOf($leadId), 'leads_worked');
        }
        foreach (array_keys($handoffs) as $leadId) {
            $bump($ownerOf($leadId), 'handoffs');
        }
        foreach ($appointments as $appointment) {
            $bump($ownerOf($appointment['lead_id']), 'ai_appointments');
        }

        $boardReps = $c->ownerId === null ? $leaderboard : array_intersect_key($leaderboard, [$c->ownerId => true]);
        $userIds = array_keys($byRep + $boardReps);
        $users = Users::query()->whereIn('id', $userIds === [] ? [0] : $userIds)->get()->keyBy('id');
        $rows = [];

        foreach ($userIds as $userId) {
            $board = $leaderboard[$userId] ?? [];
            $rows[] = [
                'user' => $users[$userId] ?? null,
                'name' => (string) ($board['name'] ?? $users[$userId]?->displayname ?? 'user #' . $userId),
                'leads_worked' => $byRep[$userId]['leads_worked'] ?? 0,
                'ai_sent' => (int) ($board['ai_sent'] ?? 0),
                'rep_sent' => (int) ($board['rep_sent'] ?? 0),
                'replies' => (int) ($board['replies'] ?? 0),
                'median_response_seconds' => $board['median_response_seconds'] ?? null,
                'handoffs' => $byRep[$userId]['handoffs'] ?? 0,
                'handoffs_worked' => self::unknown(self::NOT_RECORDED_OUTCOME),
                'handoffs_awaiting' => self::unknown(self::NOT_RECORDED_OUTCOME),
                'success_rate' => self::unknown(self::NOT_RECORDED_OUTCOME),
                'ai_appointments' => $byRep[$userId]['ai_appointments'] ?? 0,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['leads_worked'] <=> $a['leads_worked']);

        return $rows;
    }

    /**
     * @param array<int, Carbon> $worked
     * @param array<int, array<string, mixed>> $engaged
     * @param array<int, array<string, mixed>> $handoffs
     * @param list<array{lead_id: int, at: Carbon, during_hours: bool|null}> $appointments
     * @return list<array<string, mixed>>
     */
    private function bySource(
        array $worked,
        array $engaged,
        array $handoffs,
        array $appointments
    ): array {
        $c = $this->cohorts;
        $incoming = array_keys($c->incoming());
        $c->loadLeads($incoming);

        $rows = [];
        $add = function (int $leadId, string $key) use (&$rows, $c): void {
            $lead = $c->lead($leadId);
            $sourceId = (int) $lead?->leads_sources_id;
            $rows[$sourceId] ??= [
                'source' => $sourceId > 0 ? $lead?->source : null,
                'name' => $sourceId > 0 ? (string) ($lead?->source?->name ?? 'source #' . $sourceId) : 'Unassigned',
                'incoming' => 0,
                'worked' => 0,
                'engaged' => 0,
                'handoffs' => 0,
                'ai_appointments' => 0,
            ];
            $rows[$sourceId][$key]++;
        };

        $sets = [
            'incoming' => $incoming,
            'worked' => array_keys($worked),
            'engaged' => array_keys($engaged),
            'handoffs' => array_keys($handoffs),
            'ai_appointments' => array_column($appointments, 'lead_id'),
        ];
        foreach ($sets as $key => $leadIds) {
            foreach ($leadIds as $leadId) {
                $add($leadId, $key);
            }
        }

        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $b['incoming'] <=> $a['incoming']);

        return $rows;
    }

    /**
     * @return array{value: int|null, reason: string|null}
     */
    private function fromLedger(int $count): array
    {
        if ($this->cohorts->endsBefore(AiOperationsCohorts::LEDGER_STARTS)) {
            return self::unknown('Send outcomes are recorded from ' . AiOperationsCohorts::LEDGER_STARTS . '.');
        }

        return [
            'value' => $count,
            'reason' => $this->cohorts->startsBefore(AiOperationsCohorts::LEDGER_STARTS)
                ? 'Send outcomes before ' . AiOperationsCohorts::LEDGER_STARTS . ' were not recorded.'
                : null,
        ];
    }

    /**
     * @param list<string> $values
     * @return list<array{name: string, key: string, count: int}>
     */
    private function countBy(array $values): array
    {
        $counts = array_count_values($values);
        arsort($counts);

        return array_map(
            static fn (string $key, int $count): array => ['name' => $key, 'key' => $key, 'count' => $count],
            array_keys($counts),
            array_values($counts)
        );
    }

    /**
     * @return list<string>
     */
    private function caveats(): array
    {
        $caveats = [
            'New vs existing is by the lead\'s created_at; a lead synced from a CRM carries its sync date.',
            'Auto-replies count as engagement until they are classified.',
            'Business hours are today\'s schedule applied to past moments.',
        ];

        if ($this->cohorts->sourceId !== null) {
            $caveats[] = 'Rep message columns are company-wide; the source filter does not narrow them.';
        }

        return $caveats;
    }
}
