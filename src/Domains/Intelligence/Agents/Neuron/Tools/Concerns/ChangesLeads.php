<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Illuminate\Support\Arr;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsLeadOwnerForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ManualFollowUpPlan;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Throwable;

/**
 * One change on one lead or on many, with at most one question to the person.
 *
 * It waits for a yes when the change ends or pauses a running follow-up plan (whoever set it), when it
 * covers several leads, or when a lead belongs to another customer than the conversation. Every other
 * check runs first, so the question lists only the leads that would really change.
 */
trait ChangesLeads
{
    use ConfirmsLeadOutsideConversation;
    use GuardsLeadOwnerForTool;
    use ResolvesLeadForTool;

    private const int MAX_LEADS = 25;

    /**
     * @return list<ToolProperty>
     */
    protected function leadProperties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The lead, when it is only one (from search_leads or the lead in context).',
                required: false,
            ),
            new ToolProperty(
                name: 'lead_ids',
                type: PropertyType::STRING,
                description: sprintf(
                    'Several leads at once: comma-separated lead ids, e.g. "12,45,88". Max %d per call.',
                    self::MAX_LEADS,
                ),
                required: false,
            ),
        ];
    }

    /**
     * @param string $action what is done to each lead, as the person reads it: "set its AI mode to off"
     * @param string|null $planEffect what happens to a running plan ("replaced"), null when it is left alone
     * @param callable(Lead): (array<string, mixed>|null) $refuse the answer for a lead that cannot or need not change
     * @param callable(Lead): array<string, mixed> $change
     * @return array<string, mixed>
     */
    protected function changeLeads(
        ?int $leadId,
        ?string $leadIds,
        ?string $confirmationToken,
        string $action,
        ?string $planEffect,
        callable $refuse,
        callable $change,
    ): array {
        $ids = CampaignDraft::ids([$leadId, ...explode(',', (string) $leadIds)]);
        if ($ids === [] || count($ids) > self::MAX_LEADS) {
            return $this->invalidArgs(sprintf('Pass lead_id, or between 1 and %d ids in lead_ids.', self::MAX_LEADS));
        }

        sort($ids);
        $several = count($ids) > 1;
        $ready = [];
        $notChanged = [];
        $isBlocked = false;

        foreach ($ids as $id) {
            $lead = $this->resolveLeadOrError($id);
            $refusal = is_array($lead) ? $lead : $this->refuseOutsideLeadToCustomer($lead)
                ?? $this->requireLeadOwnerOrAdminOrError($lead, $action)
                ?? $refuse($lead);

            if ($refusal === null) {
                $ready[] = $lead;
            } elseif (! $several) {
                return $refusal;
            } else {
                $notChanged[] = $this->leadNotChanged($id, $refusal);
                $isBlocked = $isBlocked || ($refusal['outcome'] ?? null) !== ToolOutcomeEnum::NOOP->value;
            }
        }

        if ($ready === []) {
            $payload = ['not_changed' => $notChanged];
            $guidance = 'Nothing was changed. Tell the person why for each lead (see not_changed).';

            return $isBlocked
                ? $this->denied('None of the leads can be changed.', $payload, $guidance)
                : $this->noop($payload, $guidance);
        }

        $unconfirmed = $this->confirmLeadChanges(
            $ready,
            $confirmationToken,
            $action,
            $planEffect,
            $several,
        );
        if ($unconfirmed !== null) {
            return $several ? [...$unconfirmed, 'not_changed' => $notChanged] : $unconfirmed;
        }

        $changed = [];
        foreach ($ready as $lead) {
            try {
                $result = $change($lead);
            } catch (Throwable $e) {
                report($e);
                $result = $this->failed(
                    'The change failed and may be half done, check the lead first: ' . $e->getMessage(),
                    ['lead_id' => $lead->getId()],
                );
            }

            if (! $several) {
                return $result;
            }

            if ($result['outcome'] === ToolOutcomeEnum::OK->value) {
                $changed[] = Arr::except($result, ['success', 'outcome', 'note', 'prompt']);
            } else {
                $notChanged[] = $this->leadNotChanged($lead->getId(), $result);
                $isBlocked = $isBlocked || $result['outcome'] !== ToolOutcomeEnum::NOOP->value;
            }
        }

        $payload = ['changed' => $changed, 'not_changed' => $notChanged];
        $guidance = 'Tell the person how many leads changed, and name each one in not_changed with its reason.';

        return match (true) {
            $changed !== [] => $this->ok($payload, $guidance),
            $isBlocked => $this->failed('None of the leads changed.', $payload, $guidance),
            default => $this->noop($payload, $guidance),
        };
    }

    /**
     * Something else the change does to this lead that the person has to agree to.
     */
    protected function leadChangeWarning(Lead $lead): ?string
    {
        return null;
    }

    protected function leadWithAffectedPlan(Lead $lead): Lead
    {
        return $lead;
    }

    /**
     * The yes covers what was shown: a plan set or replaced while the question waited is asked about again.
     *
     * @param list<Lead> $leads
     * @return array<string, mixed>|null
     */
    private function confirmLeadChanges(
        array $leads,
        ?string $confirmationToken,
        string $action,
        ?string $planEffect,
        bool $several,
    ): ?array {
        $mustAsk = $several;
        $shown = [];
        $arguments = [];
        $lines = [];

        foreach ($leads as $lead) {
            $planLead = $planEffect !== null ? $this->leadWithAffectedPlan($lead) : $lead;
            $plan = $planEffect !== null ? $planLead->getFollowUpPlan() : null;
            $warning = $this->leadChangeWarning($lead);
            $isOutside = $this->isOutsideConversation($lead);
            $mustAsk = $mustAsk || $plan !== null || $warning !== null || $isOutside;

            $customer = $lead->people?->getName() ?: 'a customer with no name';
            $planLine = $plan !== null ? $this->describeRunningPlan($planLead, $plan) . " will be {$planEffect}" : null;

            $shown[] = array_filter([
                'lead_id' => $lead->getId(),
                'lead_customer' => $customer,
                'active_plan' => $planLine,
            ]);
            $arguments[] = [
                'lead_id' => $lead->getId(),
                'people_id' => (int) $lead->people_id,
                'plan' => $plan !== null
                    ? [$planLead->getId(), $plan->setByUsersId, $plan->setAt->toIso8601String()]
                    : null,
                'warning' => $warning,
            ];
            $lines[] = implode('; ', array_filter([
                sprintf('lead %d, %s', $lead->getId(), $customer),
                $planLine,
                $warning,
                $isOutside ? 'not the customer of this conversation' : null,
            ]));
        }

        if (! $mustAsk) {
            return null;
        }

        $answer = $this->requireConfirmation(
            action: 'change_leads',
            arguments: ['action' => $action, 'leads' => $arguments],
            confirmationToken: $confirmationToken,
            summary: sprintf('Asked to %s. %s.', $action, ucfirst(implode('. ', $lines))),
            stopsSomething: in_array($planEffect, ['cancelled', 'paused'], true),
        );
        if ($answer === null) {
            return null;
        }

        return [
            ...($several ? ['leads' => $shown] : $shown[0]),
            'conversation_customer' => $this->conversationPerson()?->getName(),
            ...$answer,
        ];
    }

    private function describeRunningPlan(Lead $lead, ManualFollowUpPlan $plan): string
    {
        $setBy = Users::query()->whereKey($plan->setByUsersId)->value('displayname');

        return sprintf(
            'the active %s follow-up plan on lead %d%s, %d of %d messages sent,',
            $plan->channel,
            $lead->getId(),
            $setBy !== null ? " set by {$setBy}" : '',
            $lead->getFollowUpStateCount(),
            $plan->maxAttempts,
        );
    }

    /**
     * @param array<string, mixed> $result
     * @return array{lead_id: int, reason: string}
     */
    private function leadNotChanged(int $leadId, array $result): array
    {
        return [
            'lead_id' => $leadId,
            'reason' => (string) ($result['error'] ?? $result['message'] ?? $result['note'] ?? 'not changed'),
        ];
    }
}
