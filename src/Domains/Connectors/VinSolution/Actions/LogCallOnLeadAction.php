<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\VinSolution\Appointments\AppointmentLeadContext;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\CustomerContactedEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * Logs one call on the lead's VinSolutions record, the way the Log Call window saves it, once per
 * lead and purpose: the lead is stamped under `$loggedAtField` after VinSolutions takes the call,
 * which keeps a retry from logging it twice. Two runs at once (two texts in the same second) are
 * kept apart by a lock; the one that waits finds the stamp.
 */
class LogCallOnLeadAction
{
    private const int OUTBOUND = 0;
    private const int LOCK_SECONDS = 60;
    private const int LOCK_WAIT_SECONDS = 30;

    public function __construct(
        protected Lead $lead,
        protected CustomerContactedEnum $contacted,
        protected string $note,
        protected CustomFieldEnum $loggedAtField,
        protected ?PhoneCallClient $client = null,
        protected ?SessionTokenService $session = null,
    ) {
    }

    /**
     * @return string when the call was logged, now or by an earlier run
     */
    public function execute(): string
    {
        $lockKey = 'vinsolution-call-' . $this->loggedAtField->value . '-' . $this->lead->getId();

        return Cache::lock($lockKey, self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            fn (): string => $this->logOnce()
        );
    }

    private function logOnce(): string
    {
        if (! empty($loggedAt = $this->lead->get($this->loggedAtField->value))) {
            return (string) $loggedAt;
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
                'CustomerContactedCode' => $this->contacted->value,
                'Note' => $this->note,
                'CompleteTask' => true,
                'AutoLeadMessageID' => null,
                'IsReadOnly' => false,
                'DialingInProgress' => false,
            ]);
        });

        $loggedAt = now()->toDateTimeString();
        $this->lead->set($this->loggedAtField->value, $loggedAt);

        return $loggedAt;
    }
}
