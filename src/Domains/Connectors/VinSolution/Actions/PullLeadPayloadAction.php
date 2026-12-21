<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Leads\LeadPayloadClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;

/**
 * Keeps the lead as its provider sent it (the ADF XML and VinSolutions' parsed JSON) as one attempt on
 * the lead, fetched once: a lead that already has its ADF attempt makes no call.
 */
class PullLeadPayloadAction
{
    public const string SOURCE = 'vinsolution';

    public function __construct(
        protected Lead $lead,
        protected ?LeadPayloadClient $client = null,
        protected ?SessionTokenService $session = null,
    ) {
    }

    public function execute(): ?LeadAttempt
    {
        $company = $this->lead->company;
        $vinLeadId = (int) $this->lead->get(CustomFieldEnum::LEADS->value);

        // Runs on every lead sync, so a company with no session stored is skipped without a log line.
        if ($vinLeadId <= 0 || ! SessionTokenService::isStored($company)) {
            return null;
        }

        if ($this->lead->attempts()->where('format', LeadAttemptFormatEnum::ADF->value)->exists()) {
            return null;
        }

        $client = $this->client ?? new LeadPayloadClient();
        $session = $this->session ?? new SessionTokenService($this->lead->app, $company);

        try {
            $payload = $session->withAccessToken(
                fn (string $token): ?array => $client->getPayload($token, $vinLeadId)
            );
        } catch (ValidationException $e) {
            // A dead session stays dead until its cookies are replaced: warn, don't report every sync.
            Log::warning('VinSolutions lead payload skipped: the session is not signed in', [
                'company_id' => $company->getId(),
                'lead_id' => $this->lead->getId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $xml = $payload['primary']['xml'] ?? null;

        if (! is_string($xml) || stripos($xml, '<adf') === false) {
            return null;
        }

        try {
            return LeadAttempt::create([
                'companies_id' => $this->lead->companies_id,
                'apps_id' => $this->lead->apps_id,
                'leads_id' => $this->lead->getId(),
                'source' => self::SOURCE,
                'format' => LeadAttemptFormatEnum::ADF,
                'processed' => 1,
                'request' => [
                    'provider' => self::SOURCE,
                    'format' => LeadAttemptFormatEnum::ADF->value,
                    'external_id' => $vinLeadId,
                    'message_id' => $payload['autoLeadMessageId'] ?? null,
                    'kind' => $payload['kind'] ?? null,
                    'received_at' => $payload['createdUtc'] ?? null,
                    'raw' => $xml,
                    'parsed' => $payload['additional']['json'] ?? null,
                ],
                'header' => [
                    'source_metadata' => $payload['primary']['sourceMetaData'] ?? null,
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another pull of the same lead stored it first.
            return null;
        }
    }
}
