<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentLeadContext;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;

/**
 * VinSolutions times how long a dealer takes to answer a new lead, and a logged outbound call is
 * what stops that clock. The agent's first message is logged as one, marked not contacted, and the
 * lead is stamped, which is what keeps a retry from logging it twice.
 */
class StopResponseClockAction
{
    private const int OUTBOUND = 0;
    private const string NOT_CONTACTED = 'N';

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
        if (! empty($stoppedAt = $this->lead->get(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value))) {
            return (string) $stoppedAt;
        }

        $context = AppointmentLeadContext::fromLead($this->lead);

        $client = $this->client ?? new PhoneCallClient();
        $session = $this->session ?? new SessionTokenService($this->lead->app, $this->lead->company);
        $session->withAccessToken(function (string $accessToken) use ($client, $context): void {
            $draft = $client->getDraft(
                $accessToken,
                (int) $context->dealerId,
                (int) $context->customerId,
                (int) $context->leadId
            );
            $phone = $draft['PhoneNumbers'][0] ?? null;

            // Everything the draft does not carry is a field the Log Call window adds on Save.
            $client->logCall($accessToken, [
                ...$draft,
                'Type' => self::OUTBOUND,
                'TypeSelected' => true,
                'NumberDialedCode' => 'A',
                'NumberDialed' => $phone['Number'] ?? null,
                'SelectedPhoneType' => $phone['Type'] ?? null,
                'CustomerContactedCode' => self::NOT_CONTACTED,
                'Note' => $this->note ?? $this->defaultNote(),
                'CompleteTask' => true,
                'AutoLeadMessageID' => null,
                'IsReadOnly' => false,
                'DialingInProgress' => false,
            ]);
        });

        $stoppedAt = now()->toDateTimeString();
        $this->lead->set(CustomFieldEnum::RESPONSE_CLOCK_STOPPED_AT->value, $stoppedAt);

        return $stoppedAt;
    }

    /**
     * The dealer reads this note in VinSolutions, and knows the agent by the name they gave it.
     */
    private function defaultNote(): string
    {
        return (Str::trimToNull($this->agent?->name) ?? 'The agent') . ' has stopped the clock.';
    }
}
