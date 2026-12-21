<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Leads;

use GuzzleHttp\Exception\ClientException;
use Kanvas\Connectors\VinSolution\Session\SessionTokenClient;

/**
 * The lead as its provider sent it: the original ADF XML plus VinSolutions' parsed JSON, read from the
 * backend of VinConnect's own payload viewer. The PublicAPI has no equivalent.
 */
class LeadPayloadClient extends SessionTokenClient
{
    private const PAYLOAD_URL = 'https://workflow.vinsolutions.com/api/crm/lead/bff/leads/id/%d/payload';

    // A plain application/json Accept gets a 404 for a lead that has a payload.
    private const MEDIA_TYPE = 'application/vnd.coxauto.v1+json';
    private const NOT_FOUND = 404;

    /**
     * @return array<string, mixed>|null null when VinSolutions holds no payload for the lead
     */
    public function getPayload(string $accessToken, int $leadId): ?array
    {
        try {
            $response = $this->client->get(
                sprintf(self::PAYLOAD_URL, $leadId),
                ['headers' => $this->headers($accessToken, self::MEDIA_TYPE)]
            );
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === self::NOT_FOUND) {
                return null;
            }

            throw $e;
        }

        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : null;
    }
}
