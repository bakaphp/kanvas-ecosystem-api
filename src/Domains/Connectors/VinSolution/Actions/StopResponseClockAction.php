<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\CustomerContactedEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * VinSolutions times how long a dealer takes to answer a new lead, and a logged outbound call is
 * what stops that clock. The agent's first message is logged as one, marked not contacted.
 */
class StopResponseClockAction
{
    public function __construct(
        protected Lead $lead,
        protected ?Agent $agent = null,
        protected ?string $note = null,
        protected ?PhoneCallClient $client = null,
        protected ?SessionTokenService $session = null,
    ) {
    }

    public function execute(): string
    {
        return new LogCallOnLeadAction(
            lead: $this->lead,
            contacted: CustomerContactedEnum::NO,
            note: $this->note ?? $this->defaultNote(),
            loggedAtField: CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT,
            client: $this->client,
            session: $this->session,
        )->execute();
    }

    /**
     * The dealer reads this note in VinSolutions, and knows the agent by the name they gave it.
     */
    private function defaultNote(): string
    {
        return (Str::trimToNull($this->agent?->name) ?? 'The agent') . ' has stopped the clock.';
    }
}
