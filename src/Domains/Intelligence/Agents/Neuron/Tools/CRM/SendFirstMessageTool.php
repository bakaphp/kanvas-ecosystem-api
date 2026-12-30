<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Support\SalesManagers;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\RequiresTurnConfirmation;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Leads\Jobs\SendFirstMessageJob;
use Kanvas\Intelligence\Leads\Services\FirstMessageEligibilityService;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Writes to customers right away, so it takes a person in the conversation who said yes in a message
 * of their own, and never the agent's own rights.
 */
#[AgentTool(name: 'Send First Message', category: 'crm')]
class SendFirstMessageTool extends Tool implements RequiresPersonPresent, RequiresSystemAgent
{
    use HasConversationHuman;
    use HasKanvasContext;
    use RequiresTurnConfirmation;

    private const int MAX_LEADS = 25;

    protected string $name = 'send_first_message';

    protected ?string $description = 'Sends the AI\'s first message to leads that never got one, by lead id, up to 25 at '
        . 'a time. The company\'s own sales agent writes each message and it goes to the customer right away. Take the '
        . 'ids from list_leads_without_first_message. The first call sends nothing: it returns who would get a message '
        . 'and who would not, to show the person. Managers can send to any lead, a salesperson only to their own. '
        . 'You cannot choose the wording; to send a written message to a segment use send_batch_message.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_ids',
                type: PropertyType::STRING,
                description: 'Comma-separated lead ids, e.g. "12,45,88". Max 25.',
                required: true,
            ),
            new ToolProperty(
                name: 'confirmation_token',
                type: PropertyType::STRING,
                description: 'Only after the person said yes in a new message: the token the first call returned.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $lead_ids, ?string $confirmation_token = null): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('first message');
        }

        if ($this->conversationHuman === null) {
            return $this->denied(
                'Nobody identified is in this conversation, so no first message can be sent from it.',
                ['executed' => false],
            );
        }

        $ids = CampaignDraft::ids(explode(',', $lead_ids));
        if ($ids === [] || count($ids) > self::MAX_LEADS) {
            return $this->invalidArgs(
                sprintf('Pass between 1 and %d lead ids.', self::MAX_LEADS),
                ['executed' => false],
            );
        }

        [$ready, $refused] = $this->split($ids);

        if ($ready === []) {
            return $this->noop(
                ['executed' => false, 'not_sent' => $refused],
                'Nothing was sent. Tell the person why for each lead (see not_sent).',
            );
        }

        $readyIds = array_map(static fn (Lead $lead): int => $lead->getId(), $ready);
        sort($readyIds);

        // The yes covers the leads that were shown: one that became sendable since needs its own.
        $pending = $this->requireConfirmation(
            action: 'send',
            arguments: ['lead_ids' => $readyIds],
            confirmationToken: $confirmation_token,
            summary: sprintf(
                'Send the first message right away to %d lead(s): %s.',
                count($ready),
                implode(', ', array_map(
                    static fn (Lead $lead): string => sprintf('%s (%d)', $lead->people?->name, $lead->getId()),
                    $ready
                ))
            ),
        );

        if ($pending !== null) {
            return [...$pending, 'not_sent' => $refused];
        }

        foreach ($ready as $lead) {
            SendFirstMessageJob::dispatch($this->app, $lead, $this->conversationHuman);
        }

        return $this->ok(
            [
                'executed' => true,
                'queued' => $readyIds,
                'not_sent' => $refused,
            ],
            'The messages are being written now and go out in the next minutes. The agent can still decide not to '
                . 'write to a lead; list_leads_without_first_message shows the ones that did not go out.',
        );
    }

    #[Override]
    protected function confirmingUserId(): int
    {
        return $this->conversationHuman->getId();
    }

    /**
     * @param list<int> $ids
     * @return array{0: list<Lead>, 1: list<array{lead_id: int, reason: string}>}
     */
    private function split(array $ids): array
    {
        $leads = Lead::query()
            ->fromApp($this->app)
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->whereIn('id', $ids)
            ->with(['people', 'company', 'source'])
            ->get()
            ->keyBy('id');

        $eligibility = new FirstMessageEligibilityService($this->app);
        $isManager = SalesManagers::includes($this->conversationHuman);
        $ready = [];
        $refused = [];

        foreach ($ids as $id) {
            $lead = $leads->get($id);
            $reason = match (true) {
                $lead === null => 'no lead with this id in the company',
                ! $isManager && (int) $lead->leads_owner_id !== $this->conversationHuman->getId()
                    => 'the lead belongs to someone else; only a manager or its owner can send it',
                default => $eligibility->blocker($lead)?->value,
            };

            if ($reason === null) {
                $ready[] = $lead;
            } else {
                $refused[] = ['lead_id' => $id, 'reason' => $reason];
            }
        }

        return [$ready, $refused];
    }
}
