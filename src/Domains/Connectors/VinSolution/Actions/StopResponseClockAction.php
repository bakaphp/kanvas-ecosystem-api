<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\CustomerContactedEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * VinSolutions times how long a dealer takes to answer a new lead, and a logged outbound call is
 * what stops that clock. Our first message is logged as one, marked not contacted.
 */
class StopResponseClockAction
{
    public function __construct(
        protected Lead $lead,
        protected string $answeredBy = 'The agent',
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
            note: $this->note ?? $this->answeredBy . ' has stopped the clock.',
            loggedAtField: CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT,
            client: $this->client,
            session: $this->session,
        )->execute();
    }
}
