<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Leads;

use GuzzleHttp\Exception\ClientException;
use Kanvas\Connectors\VinSolution\Session\SessionTokenClient;

/**
 * A lead and its customer as VinConnect's own panels read them.
 */
class LeadDetailClient extends SessionTokenClient
{
    private const LEAD_URL = 'https://workflow.vinsolutions.com/api/crm/lead/bff/leads/id/%d';
    private const CUSTOMER_URL = 'https://customerwfe.vinsolutions.com/api/customers/%d?dealerId=%d';
    private const PREFERENCES_URL = 'https://customerwfe.vinsolutions.com/api/customers/%d/preferences?dealerId=%d';

    // A plain application/json Accept gets a 404 for a lead that exists.
    private const MEDIA_TYPE = 'application/vnd.coxauto.v1+json';
    private const NOT_FOUND = 404;

    /**
     * @return array<string, mixed>|null
     */
    public function lead(string $accessToken, int $leadId): ?array
    {
        $detail = $this->read($accessToken, sprintf(self::LEAD_URL, $leadId))['leadDetail'] ?? null;

        return is_array($detail) ? $detail : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function customer(string $accessToken, int $customerId, int $dealerId): ?array
    {
        return $this->read($accessToken, sprintf(self::CUSTOMER_URL, $customerId, $dealerId));
    }

    /**
     * @return array<string, mixed>|null what the customer agreed to: texts per phone, calls and emails overall
     */
    public function preferences(string $accessToken, int $customerId, int $dealerId): ?array
    {
        $url = sprintf(self::PREFERENCES_URL, $customerId, $dealerId);
        $detail = $this->read($accessToken, $url)['contactDetail'] ?? null;

        return is_array($detail) ? $detail : null;
    }

    private function read(string $accessToken, string $url): ?array
    {
        try {
            $response = $this->client->get($url, ['headers' => $this->headers($accessToken, self::MEDIA_TYPE)]);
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
