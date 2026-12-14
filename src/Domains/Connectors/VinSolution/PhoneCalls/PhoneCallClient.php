<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\PhoneCalls;

use Kanvas\Connectors\VinSolution\Session\SessionTokenClient;
use Kanvas\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;

/**
 * The CarDashboard "Log Call" API. A call is logged the way the window does it: read the draft
 * VinSolutions prepares for the lead, which carries the customer's phones as the CRM stores them,
 * and post it back with the answers filled in.
 */
class PhoneCallClient extends SessionTokenClient
{
    private const PHONE_CALL_URL = 'https://crsb.vinsolutions.com/activities/phonecall';

    /**
     * @return array<string, mixed>
     */
    public function getDraft(
        string $accessToken,
        int $dealerId,
        int $customerId,
        int $leadId
    ): array {
        $response = $this->client->get(
            self::PHONE_CALL_URL,
            [
                'headers' => $this->headers($accessToken),
                'query' => [
                    'dealerID' => $dealerId,
                    'globalCustomerID' => $customerId,
                    'autoLeadID' => $leadId,
                ],
            ]
        );

        return $this->dataOf($response, 'VinSolutions did not open a call for this lead');
    }

    /**
     * @param array<string, mixed> $call the draft with the answers filled in
     */
    public function logCall(string $accessToken, array $call): void
    {
        $response = $this->client->post(
            self::PHONE_CALL_URL . '/',
            [
                'headers' => $this->headers($accessToken),
                'json' => $call,
            ]
        );

        $this->dataOf($response, 'VinSolutions did not log the call');
    }

    /**
     * Both calls answer 200 with `{Data, Success, Messages}`; a refusal is `Success: false`, not a status.
     *
     * @return array<string, mixed>
     */
    private function dataOf(ResponseInterface $response, string $failure): array
    {
        $body = json_decode((string) $response->getBody(), true);

        if (! is_array($body) || ($body['Success'] ?? false) !== true) {
            $messages = is_array($body) ? (array) ($body['Messages'] ?? []) : [];

            throw new ValidationException($messages === [] ? $failure : $failure . ': ' . json_encode($messages));
        }

        return is_array($body['Data'] ?? null) ? $body['Data'] : [];
    }
}
