<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Actions;

use Exception;
use GuzzleHttp\Client as GuzzleClient;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * The linked fields as the legacy Gewaer API builds them, kept only as the fallback behind the
 * `sales_assist_linked_fields_from_legacy` app setting.
 *
 * @deprecated remove, with the setting, once BuildLeadLinkedFieldsAction has run in production without one
 */
class FetchLegacyLinkedFieldsAction
{
    public const string API_URL_SETTING = 'sales_assist_api_url';

    public function __construct(
        private readonly Lead $lead,
    ) {
    }

    public function execute(): array
    {
        $baseUrl = $this->lead->app->get(self::API_URL_SETTING);

        if (empty($baseUrl)) {
            throw new Exception('Sales Assist API URL not configured in app settings (' . self::API_URL_SETTING . ')');
        }

        $client = new GuzzleClient([
            'timeout' => 90,
            'connect_timeout' => 10,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);

        $url = sprintf(
            '%s/v2/leads/%s/pdf-linked-fields?key=%s&kanvas=true',
            rtrim($baseUrl, '/'),
            $this->lead->uuid,
            $this->lead->company->uuid
        );

        $response = $client->get($url);

        if ($response->getStatusCode() !== 200) {
            throw new Exception('API returned status code: ' . $response->getStatusCode());
        }

        $data = json_decode($response->getBody()->getContents(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON response: ' . json_last_error_msg());
        }

        return $data ?: [];
    }
}
