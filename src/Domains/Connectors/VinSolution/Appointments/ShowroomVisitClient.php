<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Appointments;

use Carbon\CarbonInterface;
use Kanvas\Connectors\VinSolution\Session\SessionTokenClient;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;

/**
 * The Showroom Visit Log behind VinConnect's CarDashboard. Read from the app bundle, not documented:
 * the date format and the customer id's field name are confirmed on the first real call.
 */
class ShowroomVisitClient extends SessionTokenClient
{
    private const VISITS_URL = 'https://vinsolutions.app.coxautoinc.com/CarDashboard/bff/showroom-visit-log/visits';

    /**
     * @return list<array<string, mixed>> the visit rows
     * @throws AppointmentOutcomeUnavailableException when the log answers with a truncated list
     */
    public function visits(
        string $accessToken,
        int $dealerId,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $response = $this->client->post(
            self::VISITS_URL,
            [
                'headers' => [
                    ...$this->headers($accessToken),
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'dealerIds' => [$dealerId],
                    'startDate' => $from->clone()->utc()->format('Y-m-d\TH:i:s.v\Z'),
                    'endDate' => $to->clone()->utc()->format('Y-m-d\TH:i:s.v\Z'),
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
