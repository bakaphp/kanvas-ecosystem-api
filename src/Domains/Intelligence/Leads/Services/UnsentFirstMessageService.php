<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\DataTransferObject\FirstMessageSetup;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessage;
use Kanvas\Intelligence\Leads\DataTransferObject\UnsentFirstMessageReport;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Integrations\Models\EntityIntegrationHistory;
use Throwable;

/**
 * The new leads nobody wrote to, and why: what the reach-out saved on the lead, else what its workflow
 * run said, else what stands in the way right now.
 */
final class UnsentFirstMessageService
{
    /** Only leads that asked for something get a first message; a walk-in or a phone-up does not. */
    private const string LEAD_TYPE = 'internet';

    /** A lead this new may still be getting its message. */
    private const int SETTLE_MINUTES = 15;

    private const int CHUNK = 300;
    private const int REASON_LENGTH = 95;

    private const string LIVE_PULL_FIELD = 'process_via_pull';
    private const string DOWNLOADED_FIELD_PREFIX = 'downloaded_from_';

    /** Where a CRM's own creation date is kept when the lead has no recorded attempt. */
    private const string CRM_CREATED_FIELD = 'vin_solution_date_in';

    private readonly FirstMessageEligibilityService $eligibility;

    /** @var array<int, bool> */
    private array $aiEnabled = [];

    public function __construct(
        private readonly Apps $app
    ) {
        $this->eligibility = new FirstMessageEligibilityService($app);
    }

    public function report(int $days, ?Companies $company = null): UnsentFirstMessageReport
    {
        $unsent = new Collection();
        $sent = [];
        $notActive = [];
        $aiOff = [];

        $this->leads($days, $company)->chunkById(
            self::CHUNK,
            function (Collection $leads) use ($unsent, &$sent, &$notActive, &$aiOff): void {
                [$leads, $ignored] = $leads
                    ->filter(fn (Lead $lead): bool => $lead->company !== null)
                    ->partition(fn (Lead $lead): bool => $this->isAiEnabled($lead->company));

                foreach ($ignored as $lead) {
                    $aiOff[(int) $lead->companies_id] ??= ['dealer' => (string) $lead->company->name, 'leads' => 0];
                    $aiOff[(int) $lead->companies_id]['leads']++;
                }

                $fields = $this->customFields($leads);
                $crmDates = $this->crmDates($leads);
                $runs = $this->lastRuns($leads);

                foreach ($leads as $lead) {
                    $leadFields = $fields->get($lead->getId(), new Collection());
                    $companyId = (int) $lead->companies_id;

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
                        run: $runs->get($lead->getId()),
                    ));
                }
            }
        );

        return new UnsentFirstMessageReport(
            days: $days,
            unsent: $unsent,
            sent: $sent,
            notActive: $notActive,
            aiOff: $aiOff,
        );
    }

    private function isAiEnabled(Companies $company): bool
    {
        return $this->aiEnabled[$company->getId()] ??= $company->isAIEnabled();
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

        try {
            $reason = $configured
                ? $this->reason($lead, $fields, $run)
                : UnsentFirstMessageReasonEnum::NO_SETUP->value;
        } catch (Throwable $e) {
            $reason = 'could not check: ' . $e->getMessage();
        }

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
            salesperson: $this->salesperson($fields),
            followUp: $configured ? $this->followUp($lead, $fields) : '-',
            crmCreatedAt: $this->date($crmDate ?? $this->text($this->value($fields, self::CRM_CREATED_FIELD))),
            declined: str_starts_with($reason, 'agent_declined'),
            configured: $configured,
        );
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function reason(Lead $lead, Collection $fields, ?EntityIntegrationHistory $run): string
    {
        $status = $this->value($fields, AgentReachOutConfigEnum::STATUS->value);

        $saved = match ($status) {
            AgentReachOutConfigEnum::STATUS_MUTED => UnsentFirstMessageReasonEnum::AI_OFF->value,
            AgentReachOutConfigEnum::STATUS_SKIPPED => $this->skipReason($fields),
            AgentReachOutConfigEnum::STATUS_FAILED => 'send failed: '
                . ($this->text($this->value($fields, AgentReachOutConfigEnum::LAST_ERROR->value)) ?: 'no error saved'),
            AgentReachOutConfigEnum::STATUS_SCHEDULED => $lead->created_at->lt(now()->subDay())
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

        return $saved
            ?? (FirstMessageEligibilityService::isPersonsAnswer(
                $this->value($fields, LeadConfigurationEnum::FIRST_ANSWER->value)
            )
                ? UnsentFirstMessageReasonEnum::SALESPERSON_ANSWERED->value
                : null)
            ?? $this->runReason($run)
            ?? $this->currentBlocker($lead)?->value
            ?? UnsentFirstMessageReasonEnum::NOTHING_STARTED_IT->value;
    }

    private function currentBlocker(Lead $lead): ?UnsentFirstMessageReasonEnum
    {
        $setup = $this->eligibility->setups->forLead($lead);

        return $this->eligibility->leadBlocker($lead, $setup instanceof FirstMessageSetup ? $setup : null);
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function skipReason(Collection $fields): string
    {
        $saved = $this->text($this->value($fields, AgentReachOutConfigEnum::REASON->value));

        return UnsentFirstMessageReasonEnum::fromSkip($saved)?->value ?? ($saved ?: 'skipped, no reason saved');
    }

    private function runReason(?EntityIntegrationHistory $run): ?string
    {
        if ($run === null) {
            return null;
        }

        $said = $this->text($run->exception) ?: $this->text($run->response);

        return match (true) {
            // The app default rule runs for every dealer: this one says nothing about the lead.
            str_contains($said, 'No agent of the company') => null,
            $said === 'ai_mode is OFF' => UnsentFirstMessageReasonEnum::AI_OFF->value,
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
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function salesperson(Collection $fields): string
    {
        $contacted = $this->text($this->value($fields, LeadConfigurationEnum::CONTACTED->value));
        $onCrm = $this->value($fields, LeadConfigurationEnum::CONNECTED_CRM->value);

        return match (true) {
            $contacted !== '' => $contacted,
            $onCrm === null => '-',
            default => $onCrm ? 'contacted' : 'waiting',
        };
    }

    /**
     * @param Collection<string, AppsCustomFields> $fields
     */
    private function followUp(Lead $lead, Collection $fields): string
    {
        $handOff = $fields->get(ConfigurationEnum::AGENT_HAND_OFF->value);

        if ($handOff !== null && ! empty($handOff->value)) {
            $at = $this->date((string) ($handOff->updated_at ?? $handOff->created_at));

            return 'handoff ' . ($at?->setTimezone($lead->company->getTimezoneOrUtc())->format('m-d H:i') ?? '');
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
     * @return Collection<int, Collection<string, AppsCustomFields>> by lead id, then field name
     */
    private function customFields(Collection $leads): Collection
    {
        $names = [
            ...array_column(AgentReachOutConfigEnum::cases(), 'value'),
            LeadConfigurationEnum::SENT_FIRST_MESSAGE_AT->value,
            LeadConfigurationEnum::FIRST_ANSWER->value,
            LeadConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value,
            LeadConfigurationEnum::CONTACTED->value,
            LeadConfigurationEnum::CONNECTED_CRM->value,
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
     * @return Collection<int, EntityIntegrationHistory> the newest first-message run of each lead
     */
    private function lastRuns(Collection $leads): Collection
    {
        $actionIds = $leads
            ->pluck('company')
            ->unique(fn (Companies $company): int => $company->getId())
            ->flatMap(fn (Companies $company): array => $this->eligibility->setups->actionIds($company))
            ->unique()
            ->all();

        return EntityIntegrationHistory::query()
            ->whereIn('entity_id', $leads->modelKeys())
            ->where('entity_namespace', Lead::class)
            ->whereIn('actions_id', $actionIds)
            ->orderBy('id')
            ->get(['id', 'entity_id', 'response', 'exception'])
            ->keyBy('entity_id');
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
