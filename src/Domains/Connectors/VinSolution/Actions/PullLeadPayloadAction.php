<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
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
 * Keeps the lead as its provider sent it as one attempt on the lead: the ADF XML with VinSolutions'
 * parsed JSON, or the JSON alone for a provider that sends no XML. Fetched once: a lead that already
 * has its original makes no call.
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

        if ($this->lead->attempts()->whereNotNull('format')->exists()) {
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
        $isAdf = is_string($xml) && stripos($xml, '<adf') !== false;
        $raw = $isAdf ? $xml : $this->jsonOf($payload['primary'] ?? null);
        $parsed = $this->jsonOf($payload['additional'] ?? null);

        if ($raw === null && $parsed === null) {
            return null;
        }

        $format = $isAdf ? LeadAttemptFormatEnum::ADF : LeadAttemptFormatEnum::JSON;

        try {
            return LeadAttempt::create([
                'companies_id' => $this->lead->companies_id,
                'apps_id' => $this->lead->apps_id,
                'leads_id' => $this->lead->getId(),
                'source' => self::SOURCE,
                'format' => $format,
                'processed' => 1,
                'request' => [
                    'provider' => self::SOURCE,
                    'format' => $format->value,
                    'external_id' => $vinLeadId,
                    'message_id' => $payload['autoLeadMessageId'] ?? null,
                    'kind' => $payload['kind'] ?? null,
                    'received_at' => $payload['createdUtc'] ?? null,
                    'raw' => $raw,
                    'parsed' => $parsed,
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

    /**
     * @return array<mixed>|null
     */
    private function jsonOf(mixed $part): ?array
    {
        $json = is_array($part) ? Str::jsonToArray($part['json'] ?? null) : null;

        return is_array($json) && $json !== [] ? $json : null;
    }
}
