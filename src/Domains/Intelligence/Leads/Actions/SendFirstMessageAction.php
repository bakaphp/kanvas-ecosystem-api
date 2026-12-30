<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\AgentReachOutAction;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\Intelligence\Leads\Enums\UnsentFirstMessageReasonEnum;
use Kanvas\Intelligence\Leads\Services\FirstMessageEligibilityService;
use Kanvas\Users\Models\Users;

/**
 * A person asks for the first message a lead never got. The dealer's own agent writes it, as on a new
 * lead, but support mode does not hold it: whoever asked is the person that hold waits for.
 */
final class SendFirstMessageAction
{
    /** Longer than an agent turn on every channel; a lock that expires mid-turn lets a second one in. */
    private const int LOCK_SECONDS = 1800;

    /**
     * @param Users|null $requestedBy null when it came from a command
     */
    public function __construct(
        private readonly Lead $lead,
        private readonly ?Users $requestedBy = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(): array
    {
        $result = Cache::lock('intelligence:first-message:lead-' . $this->lead->getId(), self::LOCK_SECONDS)
            ->get(fn (): array => $this->send());

        return $result === false ? $this->refused(UnsentFirstMessageReasonEnum::IN_PROGRESS) : $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function send(): array
    {
        $this->lead->refresh();
        $eligibility = new FirstMessageEligibilityService($this->lead->app);
        $blocker = $eligibility->blocker($this->lead);

        if ($blocker !== null) {
            return $this->refused($blocker);
        }

        // The reach-out refuses a claimed lead for good; the claim left here belongs to a dead worker.
        if ($this->lead->get(AgentReachOutConfigEnum::STATUS->value) === AgentReachOutConfigEnum::STATUS_IN_PROGRESS) {
            $this->lead->set(AgentReachOutConfigEnum::STATUS->value, AgentReachOutConfigEnum::STATUS_PENDING);
        }

        $setup = $eligibility->setups->forLead($this->lead);
        $result = new AgentReachOutAction(
            lead: $this->lead,
            params: $setup->params,
            deferDelivery: false,
            agent: $setup->agent,
        )->execute();

        AgentReachOutAction::announceReachOut($this->lead, $setup->agent, $result);

        $this->lead->emitLedgerEvent('lead.first_message.requested', payload: [
            'status' => $result['status'] ?? null,
            'agent_id' => $setup->agent->getId(),
            'by_users_id' => $this->requestedBy?->getId(),
        ]);

        return $result;
    }

    /**
     * @return array{status: string, message: string}
     */
    private function refused(UnsentFirstMessageReasonEnum $reason): array
    {
        return ['status' => 'refused', 'message' => $reason->value];
    }
}
