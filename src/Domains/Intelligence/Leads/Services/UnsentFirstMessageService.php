<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Actions\RecordFirstAnswerAction;
use Kanvas\Companies\Enums\ConfigurationEnum as CompanyConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Leads\Contracts\StopsResponseClock;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\Leads\Concerns\DescribesReportedLead;
use Kanvas\Intelligence\Leads\DataTransferObject\FirstMessageSetup;
use Kanvas\Intelligence\Leads\DataTransferObject\RunningResponseClock;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessageReport;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Integrations\Models\EntityIntegrationHistory;
use Throwable;

/**
 * The new leads nobody wrote to, and why: what the reach-out saved on the lead, else what its workflow
 * run said, else what stood in the way. The AI mode is the one of the hour the lead came in: a dealer
 * can have it off by day and on at night.
 */
final class UnsentFirstMessageService
{
    use DescribesReportedLead;

    /** Only leads that asked for something get a first message; a walk-in or a phone-up does not. */
    private const string LEAD_TYPE = 'internet';

    /** A lead this new may still be getting its message. */
    private const int SETTLE_MINUTES = 15;

    /** How long past the dealer's delay a held message may still be on its way out. */
    private const int HOLD_MARGIN_MINUTES = 60;

    private const int CHUNK = 300;
    private const int REASON_LENGTH = 95;

    private const string LIVE_PULL_FIELD = 'process_via_pull';
    private const string DOWNLOADED_FIELD_PREFIX = 'downloaded_from_';

    /** Where a CRM's own creation date is kept when the lead has no recorded attempt. */
    private const string CRM_CREATED_FIELD = 'vin_solution_date_in';

    private readonly FirstMessageEligibilityService $eligibility;
    private readonly LeadConfigurationService $configuration;

    public function __construct(
        private readonly Apps $app
    ) {
        $this->eligibility = new FirstMessageEligibilityService($app);
        $this->configuration = new LeadConfigurationService();
    }

    public function report(int $days, ?Companies $company = null, bool $onlyAiActive = false): UnsentFirstMessageReport
    {
        $unsent = new Collection();
        $sent = [];
        $notActive = [];
        $clocksRunning = new Collection();
        $clocksStopped = [];

        $this->leads($days, $company)->chunkById(
            self::CHUNK,
            function (Collection $leads) use (
                $unsent,
                &$sent,
                &$notActive,
                $clocksRunning,
                &$clocksStopped,
                $onlyAiActive
            ): void {
                $leads = $leads->filter(
                    fn (Lead $lead): bool => $lead->company !== null
                        && (! $onlyAiActive || $lead->company->isAIEnabled())
                );
                $companies = $leads->pluck('company')->keyBy(fn (Companies $company): int => $company->getId());
                $clocks = $companies->map($this->eligibility->setups->responseClocks(...));
                $fields = $this->customFields($leads, $clocks);
                $crmDates = $this->crmDates($leads);
                $firstMessageActions = $companies->flatMap($this->eligibility->setups->actionIds(...))->unique();
                $runs = $this->runs(
                    $leads,
                    $clocks->flatMap(fn (array $activities): array => array_keys($activities))
                        ->concat($firstMessageActions)
                );

                foreach ($leads as $lead) {
                    $leadFields = $fields->get($lead->getId(), new Collection());
                    $leadRuns = $runs->get($lead->getId(), new Collection());
                    $companyId = (int) $lead->companies_id;

                    $clock = $this->clock(
                        lead: $lead,
                        fields: $leadFields,
                        activities: $clocks->get($companyId),
                        runs: $leadRuns,
                    );
                    if ($clock instanceof RunningResponseClock) {
                        $clocksRunning->push($clock);
                    } elseif ($clock) {
                        $clocksStopped[$companyId] = ($clocksStopped[$companyId] ?? 0) + 1;
                    }

                    if ($this->wasSent($leadFields)) {
                        $sent[$companyId] = ($sent[$companyId] ?? 0) + 1;

                        continue;
                    }

                    $status = $lead->getRelationValue('status')?->name;
                    if ($status === null || ! $lead->isActive()) {
                        $status ??= 'no status';
                        $notActive[$companyId][$status] = ($notActive[$companyId][$status] ?? 0) + 1;

                        continue;
                    }

                    $unsent->push($this->row(
                        lead: $lead,
                        status: $status,
                        fields: $leadFields,
                        crmDate: $crmDates[$lead->getId()] ?? null,
                        run: $leadRuns->whereIn('actions_id', $firstMessageActions)->last(),
                    ));
                }
            }
        );

        return new UnsentFirstMessageReport(
            days: $days,
            unsent: $unsent,
            sent: $sent,
            notActive: $notActive,
            clocksRunning: $clocksRunning
                ->sortByDesc(fn (RunningResponseClock $row): int => (int) $row->lead->created_at->getTimestamp())
                ->values(),
            clocksStopped: $clocksStopped,
        );
    }

    /**
     * A person's first message counts like the AI's, whatever happened to the lead since.
     *
     * @param Collection<string, AppsCustomFields> $fields
     * @param array<int, class-string<StopsResponseClock>> $activities
     * @param Collection<int, EntityIntegrationHistory> $runs
     * @return RunningResponseClock|bool true when it was stopped, false when there is none to stop yet
     */
    private function clock(
        Lead $lead,
        Collection $fields,
        array $activities,
        Collection $runs,
    ): RunningResponseClock|bool {
        $answer = $this->value($fields, LeadConfigurationEnum::FIRST_ANSWER->value);
        $activities = array_filter(
            $activities,
            fn (string $activity): bool => ! empty($fields->get($activity::crmLeadField())?->value)
        );

        if ($activities === []
            || (empty($answer) && ! $this->wasSent($fields))
            || $lead->created_at->lt(RecordFirstAnswerAction::LEADS_SINCE)
        ) {
            return false;
        }

        foreach ($activities as $activity) {
            if (! empty($fields->get($activity::clockStoppedField())?->value)) {
                return true;
            }
        }

        $answeredAt = $this->answeredAt($answer) ?? $this->setAt(
            $fields->get(LeadConfigurationEnum::FIRST_ANSWER->value)
                ?? $fields->get(LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value)
                ?? $fields->get(AgentReachOutConfigEnum::STATUS->value)
        );

        // The CRM is told right after the message goes out, by a queued run.
        if ($answeredAt?->gt(now()->subMinutes(self::SETTLE_MINUTES))) {
            return false;
        }

        // Only the lead's own CRM: another one's rule runs on it too, and is skipped.
        $run = $runs->whereIn('actions_id', array_keys($activities))->last();

        return new RunningResponseClock(
            lead: $lead,
            answeredAt: $answeredAt,
            answeredBy: FirstMessageEligibilityService::isPersonsAnswer($answer) ? 'salesperson' : 'AI',
            reason: $this->readable(match (true) {
                $run !== null => $this->text($run->exception) ?: $this->text($run->response) ?: 'it ran, nothing saved',
                empty($answer) => 'the message was not recorded as the first answer',
                default => 'it never ran',
            }),
        );
    }

    /**
     * @return Builder<Lead>
     */
    private function leads(int $days, ?Companies $company): Builder
    {
        $types = LeadType::query()
            ->where('apps_id', $this->app->getId())
            ->where('name', 'like', '%' . self::LEAD_TYPE . '%')
            ->pluck('id');

        return Lead::query()
            ->fromApp($this->app)
            ->when($company !== null, fn (Builder $query): Builder => $query->fromCompany($company->getId()))
            ->notDeleted()
            ->whereIn('leads_types_id', $types)
            ->whereBetween('created_at', [now()->subDays($days), now()->subMinutes(self::SETTLE_MINUTES)])
            ->with(['people', 'company', 'source', 'status']);
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function row(
        Lead $lead,
        string $status,
        Collection $fields,
        ?string $crmDate,
        ?EntityIntegrationHistory $run,
    ): UnsentFirstMessage {
        $configured = $this->eligibility->setups->isConfigured($lead->company);
        $aiMode = null;

        try {
            $aiMode = $configured ? $this->aiModeOnArrival($lead, $fields) : null;
            $reason = $configured
                ? $this->reason($lead, $fields, $run, $aiMode?->isOff() ?? false)
                : UnsentFirstMessageReasonEnum::NO_SETUP->value;
        } catch (Throwable $e) {
            $reason = 'could not check: ' . $e->getMessage();
        }

        $declined = str_starts_with($reason, 'agent_declined');

        return new UnsentFirstMessage(
            lead: $lead,
            reason: $this->readable($reason),
            cameBy: $this->cameBy($fields),
            status: $status,
            reachOutStatus: $this->text($this->value($fields, AgentReachOutConfigEnum::STATUS->value)) ?: '-',
            // A dealer with no setup is only counted, so its leads skip the per-lead queries.
            email: $configured ? $this->reachable($lead->people?->getEmails()) : '-',
            cell: $configured ? $this->reachable($lead->people?->getCellPhones()) : '-',
            channel: $this->text($this->value($fields, LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value)) ?: '-',
            salesperson: $this->salesperson($lead, $fields),
            followUp: $configured ? $this->followUp($lead, $fields) : '-',
            crmCreatedAt: $this->date($crmDate ?? $this->text($this->value($fields, self::CRM_CREATED_FIELD))),
            aiMode: $aiMode->value ?? '-',
            declined: $declined,
            // A reason outside the enum is an error somebody has to read.
            needsReview: ! $declined
                && (UnsentFirstMessageReasonEnum::tryFrom($reason)?->needsReview() ?? true),
            configured: $configured,
        );
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function reason(
        Lead $lead,
        Collection $fields,
        ?EntityIntegrationHistory $run,
        bool $aiWasOff,
    ): string {
        $status = $this->value($fields, AgentReachOutConfigEnum::STATUS->value);

        $saved = match ($status) {
            AgentReachOutConfigEnum::STATUS_MUTED => $this->mutedReason($lead, $fields, $aiWasOff)->value,
            AgentReachOutConfigEnum::STATUS_SKIPPED => $this->skipReason($fields),
            AgentReachOutConfigEnum::STATUS_FAILED => 'send failed: '
                . ($this->text($this->value($fields, AgentReachOutConfigEnum::LAST_ERROR->value)) ?: 'no error saved'),
            AgentReachOutConfigEnum::STATUS_SCHEDULED => $this->isHoldOverdue($lead, $fields)
                ? UnsentFirstMessageReasonEnum::HELD_NEVER_SENT->value
                : UnsentFirstMessageReasonEnum::HELD->value,
            AgentReachOutConfigEnum::STATUS_PENDING => UnsentFirstMessageReasonEnum::NEVER_FINISHED->value,
            AgentReachOutConfigEnum::STATUS_IN_PROGRESS => FirstMessageEligibilityService::isStuck(
                $fields->get(AgentReachOutConfigEnum::STATUS->value)
            )
                ? UnsentFirstMessageReasonEnum::NEVER_FINISHED->value
                : UnsentFirstMessageReasonEnum::IN_PROGRESS->value,
            default => null,
        };

        if ($saved !== null) {
            return $saved;
        }

        $ran = $this->runReason($run, $aiWasOff);

        // What broke stays the reason, whatever changed on the lead since.
        if ($ran !== null && $this->text($run?->exception) !== '') {
            return $ran;
        }

        // The old first message rule answers for a lead it had no reason to write to like for any other.
        $blocker = $this->arrivalBlocker($lead, $fields, $aiWasOff);

        return $blocker->needsReview() ? $ran ?? $blocker->value : $blocker->value;
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function isHoldOverdue(Lead $lead, Collection $fields): bool
    {
        $status = $fields->get(AgentReachOutConfigEnum::STATUS->value);
        $delay = (int) ($lead->company->get(CompanyConfigurationEnum::MESSAGE_MINUTES_INTERVAL->value) ?? 60);

        return Carbon::parse($status?->updated_at ?? $status?->created_at ?? $lead->created_at)
            ->lt(now()->subMinutes($delay + self::HOLD_MARGIN_MINUTES));
    }

    /**
     * Nothing was saved about this lead, so it is what stood in the way when it came in. A salesperson
     * who got to it afterwards is not why the message never started.
     *
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function arrivalBlocker(Lead $lead, Collection $fields, bool $aiWasOff): UnsentFirstMessageReasonEnum
    {
        $setup = $this->eligibility->setups->forLead($lead);
        $blocker = $this->eligibility->leadBlocker(
            $lead,
            $setup instanceof FirstMessageSetup ? $setup : null,
            $aiWasOff
        );

        return match ($blocker) {
            null => UnsentFirstMessageReasonEnum::NOTHING_STARTED_IT,
            UnsentFirstMessageReasonEnum::AI_OFF => UnsentFirstMessageReasonEnum::AI_OFF_ON_ARRIVAL,
            UnsentFirstMessageReasonEnum::SALESPERSON_ANSWERED,
            UnsentFirstMessageReasonEnum::ALREADY_CONTACTED => $this->wasContactedBy($lead, $fields, $this->settledAt($lead))
                ? $blocker
                : UnsentFirstMessageReasonEnum::NEVER_STARTED_THEN_CONTACTED,
            default => $blocker,
        };
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function wasContactedBy(Lead $lead, Collection $fields, Carbon $moment): bool
    {
        $marks = [
            LeadConfigurationEnum::CONTACTED->value => $lead->hasBeenContacted(),
            LeadConfigurationEnum::CONNECTED_CRM->value => $lead->isConnectedOnCrm(),
            LeadConfigurationEnum::CONNECTED_ENGAGE->value => $lead->isConnectedOnEngage(),
            LeadConfigurationEnum::FIRST_ANSWER->value => FirstMessageEligibilityService::isPersonsAnswer(
                $this->value($fields, LeadConfigurationEnum::FIRST_ANSWER->value)
            ),
        ];

        foreach (array_keys(array_filter($marks)) as $name) {
            if (! $this->wasSetAfter($fields->get($name), $moment)) {
                return true;
            }
        }

        return false;
    }

    private function wasSetAfter(?AppsCustomFields $field, Carbon $moment): bool
    {
        $setAt = $this->setAt($field);

        return $setAt !== null && $setAt->gt($moment);
    }

    private function answeredAt(mixed $answer): ?Carbon
    {
        return $this->date($this->text(((array) $answer)['at'] ?? null));
    }

    private function setAt(?AppsCustomFields $field): ?Carbon
    {
        $setAt = $field?->updated_at ?? $field?->created_at;

        return $setAt === null ? null : Carbon::parse($setAt);
    }

    private function settledAt(Lead $lead): Carbon
    {
        return $lead->created_at->copy()->addMinutes(self::SETTLE_MINUTES);
    }

    /**
     * The AI was found off when the message was due. A salesperson who had the lead by then, or a person
     * who switched the AI off, is the reason; the clock alone turning it off is not.
     *
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function mutedReason(Lead $lead, Collection $fields, bool $aiWasOff): UnsentFirstMessageReasonEnum
    {
        $pin = $fields->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value);
        $mutedAt = $this->setAt($fields->get(AgentReachOutConfigEnum::STATUS->value)) ?? now();

        return match (true) {
            $aiWasOff => UnsentFirstMessageReasonEnum::AI_OFF_ON_ARRIVAL,
            $this->wasContactedBy($lead, $fields, $mutedAt) => UnsentFirstMessageReasonEnum::ALREADY_CONTACTED,
            ! empty($pin?->value) && ! $this->wasSetAfter($pin, $mutedAt) => UnsentFirstMessageReasonEnum::AI_OFF,
            default => UnsentFirstMessageReasonEnum::AI_TURNED_OFF,
        };
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function aiModeOnArrival(Lead $lead, Collection $fields): ?IntelligenceModeEnum
    {
        $wasOpen = $this->configuration->isWithinWorkingHours($lead, $lead->created_at);
        $pin = LeadConfigurationEnum::AI_MODE_IS_MANUAL->value;

        // A mode a person picked later says nothing about the one the lead came in with.
        if (! empty($this->value($fields, $pin)) && $this->wasSetAfter($fields->get($pin), $this->settledAt($lead))) {
            return IntelligenceModeEnum::tryFrom(
                (string) $this->configuration->newLeadDefaults($lead, $wasOpen)[0]
            );
        }

        return $lead->resolveAiMode($wasOpen);
    }

    private function aiOff(bool $wasOffOnArrival): UnsentFirstMessageReasonEnum
    {
        return $wasOffOnArrival
            ? UnsentFirstMessageReasonEnum::AI_OFF_ON_ARRIVAL
            : UnsentFirstMessageReasonEnum::AI_TURNED_OFF;
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function skipReason(Collection $fields): string
    {
        $saved = $this->text($this->value($fields, AgentReachOutConfigEnum::REASON->value));

        return UnsentFirstMessageReasonEnum::fromSkip($saved)?->value ?? ($saved ?: 'skipped, no reason saved');
    }

    private function runReason(?EntityIntegrationHistory $run, bool $aiWasOff): ?string
    {
        if ($run === null) {
            return null;
        }

        $said = $this->text($run->exception) ?: $this->text($run->response);

        return match (true) {
            // The app default rule runs for every dealer: this one says nothing about the lead.
            str_contains($said, 'No agent of the company') => null,
            $said === 'ai_mode is OFF' => $this->aiOff($aiWasOff)->value,
            str_starts_with($said, 'First message disabled by') => UnsentFirstMessageReasonEnum::FIRST_MESSAGE_OFF->value,
            // Dealertrack writes to its own leads first.
            str_starts_with($said, 'Lead source is ') => UnsentFirstMessageReasonEnum::SOURCE_NOT_ALLOWED->value,
            default => 'it ran and stopped: ' . ($said ?: 'nothing saved'),
        };
    }

    /**
     * Errors carry class names, and a decline is the agent's own sentence: shortened and grouped by the
     * intent it names, the same cause reads as one line.
     */
    private function readable(string $reason): string
    {
        if (str_starts_with($reason, 'agent_declined')
            && preg_match('/\b[A-Z]{3,}(?:_[A-Z]+)+\b/', $reason, $intent) === 1
        ) {
            return 'agent declined: no reply for intent ' . $intent[0];
        }

        return mb_strimwidth(
            (string) preg_replace(['/\[?(?:\w+\\\\+)+(\w+)\]?/', '/\s+/'], ['$1', ' '], $reason),
            0,
            self::REASON_LENGTH,
            '...'
        );
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function wasSent(Collection $fields): bool
    {
        return FirstMessageEligibilityService::wasSent(
            $this->value($fields, AgentReachOutConfigEnum::STATUS->value),
            $this->value($fields, LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value),
            $this->value($fields, LeadConfigurationEnum::FIRST_ANSWER->value)
        );
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function cameBy(Collection $fields): string
    {
        return match (true) {
            ! empty($this->value($fields, self::LIVE_PULL_FIELD)) => 'live pull',
            $fields->contains(
                fn (AppsCustomFields $field, string $name): bool => ! empty($field->value)
                    && str_starts_with($name, self::DOWNLOADED_FIELD_PREFIX)
            ) => 'command',
            default => 'no mark',
        };
    }

    /**
     * A contact with no message is one the CRM or a person marked: a call, or a text sent outside Kanvas.
     *
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function salesperson(Lead $lead, Collection $fields): string
    {
        $answer = $this->value($fields, LeadConfigurationEnum::FIRST_ANSWER->value);

        if (FirstMessageEligibilityService::isPersonsAnswer($answer)) {
            return 'sent a message ' . $this->onDealersClock($lead, $this->answeredAt($answer));
        }

        $contacted = $this->text($this->value($fields, LeadConfigurationEnum::CONTACTED->value));
        $onCrm = $this->value($fields, LeadConfigurationEnum::CONNECTED_CRM->value);

        $said = match (true) {
            $contacted !== '' => $contacted,
            $onCrm === null => '-',
            default => $onCrm ? 'contacted' : 'waiting',
        };
        $messagesAreRecorded = $lead->created_at->gte(RecordFirstAnswerAction::LEADS_SINCE);

        return $said === LeadGroupStatusEnum::CONTACTED->value && $messagesAreRecorded
            ? 'contacted, no message'
            : $said;
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function followUp(Lead $lead, Collection $fields): string
    {
        $handOff = $fields->get(ConfigurationEnum::AGENT_HAND_OFF->value);

        if ($handOff !== null && ! empty($handOff->value)) {
            return 'handoff '
                . $this->onDealersClock($lead, $this->setAt($handOff));
        }

        return $lead->isAiFollowUpEnabled() ? 'on' : 'off';
    }

    /**
     * @param Collection<int, Contact>|null $contacts
     */
    private function reachable(?Collection $contacts): string
    {
        $contacts = $contacts?->filter(fn (Contact $contact): bool => trim((string) $contact->value) !== '');

        return match (true) {
            $contacts === null || $contacts->isEmpty() => 'no',
            $contacts->contains(fn (Contact $contact): bool => ! $contact->isOptedOut()) => 'yes',
            default => 'opted out',
        };
    }

    /**
     * Read in one query: a lead's own get() costs two round trips per field.
     *
     * @param Collection<int, Lead> $leads
     * @param Collection<int, array<int, class-string<StopsResponseClock>>> $clocks by company id
     * @return Collection<int, Collection<string, AppsCustomFields>> by lead id, then field name
     */
    private function customFields(Collection $leads, Collection $clocks): Collection
    {
        $names = [
            ...$clocks->flatten()->unique()->flatMap(
                fn (string $activity): array => [$activity::crmLeadField(), $activity::clockStoppedField()]
            ),
            ...array_column(AgentReachOutConfigEnum::cases(), 'value'),
            LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value,
            LeadConfigurationEnum::FIRST_ANSWER->value,
            LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value,
            LeadConfigurationEnum::CONTACTED->value,
            LeadConfigurationEnum::CONNECTED_CRM->value,
            LeadConfigurationEnum::CONNECTED_ENGAGE->value,
            LeadConfigurationEnum::AI_MODE_IS_MANUAL->value,
            ConfigurationEnum::AGENT_HAND_OFF->value,
            self::LIVE_PULL_FIELD,
            self::CRM_CREATED_FIELD,
        ];

        return AppsCustomFields::query()
            ->whereIn('model_name', [Lead::class, SystemModules::getLegacyNamespace(Lead::class)])
            ->whereIn('entity_id', $leads->modelKeys())
            ->where(
                fn (Builder $query): Builder => $query
                    ->whereIn('name', $names)
                    ->orWhere('name', 'like', self::DOWNLOADED_FIELD_PREFIX . '%')
            )
            ->where('is_deleted', StateEnums::NO->getValue())
            ->orderBy('id')
            ->get()
            ->groupBy('entity_id')
            ->map(fn (Collection $fields): Collection => $fields->keyBy('name'));
    }

    /**
     * @param Collection<int, Lead> $leads
     * @return array<int, string> when each lead's CRM says it was created, by its first attempt
     */
    private function crmDates(Collection $leads): array
    {
        return LeadAttempt::query()
            ->whereIn('leads_id', $leads->modelKeys())
            ->orderByDesc('id')
            ->get(['leads_id', 'request'])
            ->mapWithKeys(fn (LeadAttempt $attempt): array => [
                (int) $attempt->leads_id => ((array) $attempt->request)['received_at'] ?? null,
            ])
            ->filter()
            ->all();
    }

    /**
     * @param Collection<int, Lead> $leads
     * @param Collection<int, int> $actionIds
     * @return Collection<int, Collection<int, EntityIntegrationHistory>> by lead, oldest first
     */
    private function runs(Collection $leads, Collection $actionIds): Collection
    {
        return EntityIntegrationHistory::query()
            ->whereIn('entity_id', $leads->modelKeys())
            ->where('entity_namespace', Lead::class)
            ->whereIn('actions_id', $actionIds->unique())
            ->orderBy('id')
            ->get(['id', 'entity_id', 'actions_id', 'response', 'exception'])
            ->groupBy('entity_id');
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function value(Collection $fields, string $name): mixed
    {
        return Str::jsonToArray($fields->get($name)?->value);
    }

    /**
     * The first sentence inside a saved error, which may be text, a list, or JSON inside either.
     */
    private function text(mixed $value): string
    {
        $value = Str::jsonToArray($value);

        if (! is_array($value)) {
            return is_scalar($value) ? trim((string) $value) : '';
        }

        foreach (['error', 'message', 'reason'] as $key) {
            $found = $this->text($value[$key] ?? null);
            if ($found !== '') {
                return $found;
            }
        }

        foreach ($value as $item) {
            $found = $this->text($item);
            if ($found !== '') {
                return $found;
            }
        }

        return '';
    }

    private function date(string $value): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value, 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
