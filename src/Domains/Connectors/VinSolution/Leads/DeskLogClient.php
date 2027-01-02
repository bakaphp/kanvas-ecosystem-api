<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Leads;

use Carbon\CarbonInterface;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use Kanvas\Connectors\VinSolution\Exceptions\DeskLogCutShortException;
use Kanvas\Connectors\VinSolution\Exceptions\SessionExpiredException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;

/**
 * VinConnect's Desk Log: every lead of a dealer for a day, whoever it is assigned to. Signed by the
 * session cookies, like the Showroom Visit Log.
 */
class DeskLogClient
{
    private const ENTRIES_URL = 'https://vinsolutions.app.coxautoinc.com/CarDashboard/bff/desklog/entries';
    private const ALL_STATUSES = '1,2,3,4,5';

    public function __construct(
        protected GuzzleClient $client = new GuzzleClient(['timeout' => 60, 'connect_timeout' => 10]),
    ) {
    }

    /**
     * @param CarbonInterface $day already in the dealer's timezone
     * @return list<array<string, mixed>>
     */
    public function entries(string $cookies, int $dealerId, CarbonInterface $day): array
    {
        try {
            $response = $this->client->get(
                self::ENTRIES_URL,
                [
                    'headers' => [
                        'Cookie' => $cookies,
                        'Accept' => 'application/json',
                        'X-Requested-With' => 'XMLHttpRequest',
                    ],
                    'query' => [
                        'startDate' => $day->format('Y-m-d'),
                        'endDate' => $day->format('Y-m-d'),
                        'leadTypeId' => '',
                        'userGroupId' => 'NULL',
                        'dealerId' => $dealerId,
                        'statusTypeId' => self::ALL_STATUSES,
                    ],
                    'allow_redirects' => false,
                ]
            );
        } catch (ClientException $e) {
            throw SessionExpiredException::isRefusal($e) ? new SessionExpiredException() : $e;
        }

        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data) || ! is_array($data['entries'] ?? null)) {
            throw SessionExpiredException::isSignInPage($response)
                ? new SessionExpiredException()
                : new VinSolutionException(
                    "VinSolutions did not answer with a desk log ({$response->getStatusCode()})"
                );
        }

        if ((bool) ($data['isLimited'] ?? false)) {
            throw new DeskLogCutShortException(
                'VinSolutions cut the desk log of ' . $day->format('Y-m-d') . ' short'
            );
        }

        return array_values($data['entries']);
    }
}
