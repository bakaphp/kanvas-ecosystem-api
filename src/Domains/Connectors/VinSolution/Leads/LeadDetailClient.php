<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Leads;

use GuzzleHttp\Exception\ClientException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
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
     * @return array<string, mixed>|null null only when VinSolutions says there is no such lead
     */
    public function lead(string $accessToken, int $leadId): ?array
    {
        return $this->read($accessToken, sprintf(self::LEAD_URL, $leadId), 'leadDetail');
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
        return $this->read(
            $accessToken,
            sprintf(self::PREFERENCES_URL, $customerId, $dealerId),
            'contactDetail'
        );
    }

    private function read(string $accessToken, string $url, ?string $part = null): ?array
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
        $data = $part === null || ! is_array($data) ? $data : ($data[$part] ?? null);

        if (! is_array($data)) {
            throw new VinSolutionException('VinSolutions answered with something other than the record asked for');
        }

        return $data;
    }
}
