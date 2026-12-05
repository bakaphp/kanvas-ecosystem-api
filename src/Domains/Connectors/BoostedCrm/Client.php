<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\BoostedCrm\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use RuntimeException;

/**
 * Boosted CRM's webhooks are Zoho CRM functions called with an API key, so only the function name
 * changes between endpoints.
 */
class Client
{
    public const string FUNCTIONS_URL = 'https://www.zohoapis.com/crm/v7/functions/';

    protected string $apiKey;

    public function __construct(
        protected CompanyInterface $company,
    ) {
        $apiKey = Str::trimToNull((string) $this->company->get(ConfigurationEnum::API_KEY->value));

        if ($apiKey === null) {
            throw new ValidationException(
                'Boosted CRM is not configured for company ' . (string) $this->company->getId()
            );
        }

        $this->apiKey = $apiKey;
    }

    /**
     * A function answers 200 with `code: success` once it ran. The key travels in the query string,
     * so a connection error, whose message quotes the full URL, is rethrown without it.
     */
    public function executeFunction(string $functionName, array $payload): array
    {
        try {
            $response = Http::timeout(30)
                ->withoutRedirecting()
                ->acceptJson()
                ->withQueryParameters(['auth_type' => 'apikey', 'zapikey' => $this->apiKey])
                ->post(self::FUNCTIONS_URL . rawurlencode($functionName) . '/actions/execute', $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                'Boosted CRM request failed: ' . str_replace($this->apiKey, '[redacted]', $e->getMessage())
            );
        }

        $body = $response->json();

        if ($response->failed() || ! is_array($body) || ($body['code'] ?? null) !== 'success') {
            throw new RuntimeException(
                sprintf('Boosted CRM %s failed [%d]: %s', $functionName, $response->status(), $response->body())
            );
        }

        return $body;
    }
}
