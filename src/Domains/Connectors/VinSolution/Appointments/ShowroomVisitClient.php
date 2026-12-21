<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Appointments;

use Carbon\CarbonInterface;
use GuzzleHttp\Client as GuzzleClient;
use Kanvas\Event\Appointments\Exceptions\AppointmentOutcomeUnavailableException;

/**
 * The Showroom Visit Log behind VinConnect's CarDashboard, called the way its own page calls it. It
 * sits behind the page's session, not the bearer token the other CarDashboard APIs take: the session
 * cookies sign the call, and it refuses one that does not say it is an XMLHttpRequest. It also wants
 * one cookie more than the token page does: without `LogInId` in the stored session it answers a 500,
 * "User not authorized".
 */
class ShowroomVisitClient
{
    private const VISITS_URL = 'https://vinsolutions.app.coxautoinc.com/CarDashboard/bff/showroom-visit-log/visits';

    public function __construct(
        protected GuzzleClient $client = new GuzzleClient(['timeout' => 30, 'connect_timeout' => 10]),
    ) {
    }

    /**
     * The log is asked by the dealer's calendar days, both included, and `dealerIds` is a string: pass
     * the two instants already in the dealer's timezone.
     *
     * @return list<array<string, mixed>> the visit rows
     * @throws AppointmentOutcomeUnavailableException when the log answers with a truncated list
     */
    public function visits(
        string $cookies,
        int $dealerId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $response = $this->client->post(
            self::VISITS_URL,
            [
                'headers' => [
                    'Cookie' => $cookies,
                    'Accept' => 'application/json',
                    'X-Requested-With' => 'XMLHttpRequest',
                ],
                'json' => [
                    'dealerIds' => (string) $dealerId,
                    'startDate' => $from->format('Y-m-d'),
                    'endDate' => $to->format('Y-m-d'),
                ],
            ]
        );

        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data) || ! isset($data['rows']) || ! is_array($data['rows'])) {
            throw new AppointmentOutcomeUnavailableException('VinSolutions showroom visit log returned no rows list');
        }

        // A cut list could leave out the very visit that makes an appointment shown.
        if ((bool) ($data['truncated'] ?? false)) {
            throw new AppointmentOutcomeUnavailableException('VinSolutions showroom visit log was truncated');
        }

        return array_values($data['rows']);
    }
}
