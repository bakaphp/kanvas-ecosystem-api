<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Appointments;

use Kanvas\Connectors\VinSolution\Session\SessionTokenClient;
use Kanvas\Exceptions\ValidationException;

/**
 * The CarDashboard appointment API. Not the PublicAPI Client: these calls take the session token from
 * SessionTokenService instead of the client_credentials one, and need no cookies.
 */
class AppointmentClient extends SessionTokenClient
{
    private const APPOINTMENT_URL = 'https://sales.vinsolutions.com/vin.api.crm.appointment/Sales';
    private const MEDIA_TYPE = 'application/vnd.coxauto.v2+json';

    /**
     * dealerId, UserId and CustomerId are all required, and limit is the literal "(page,size)" string.
     * Items read back under other names than the create payload: startTimeUtc/endTimeUtc, status
     * ACTIVE|CANCELLED, purpose "SALES_APPOINTMENT".
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAppointments(
        string $accessToken,
        int $dealerId,
        int $userId,
        int $customerId,
        int $pageNumber = 1,
        int $pageSize = 50,
        bool $failIfUnreadable = false,
    ): array {
        $response = $this->client->get(
            self::APPOINTMENT_URL,
            [
                'headers' => $this->headers($accessToken, self::MEDIA_TYPE),
                'query' => [
                    'dealerId' => $dealerId,
                    'UserId' => $userId,
                    'CustomerId' => $customerId,
                    'limit' => '(' . $pageNumber . ',' . $pageSize . ')',
                ],
            ]
        );

        $data = json_decode((string) $response->getBody(), true);
        $items = is_array($data) ? ($data['items'] ?? null) : null;

        if (is_array($items)) {
            return $items;
        }

        // A caller deciding no-shows from this list cannot take a body it could not read for an empty
        // one. A zero count with no list is still an answer.
        $answeredNone = is_array($data) && isset($data['count']) && (int) $data['count'] === 0;

        if (! $answeredNone && $failIfUnreadable) {
            throw new ValidationException('VinSolutions returned no appointment list');
        }

        return [];
    }

    public function createSalesAppointment(string $accessToken, AppointmentData $appointment): string
    {
        $response = $this->client->post(
            self::APPOINTMENT_URL,
            [
                'headers' => [
                    ...$this->headers($accessToken, self::MEDIA_TYPE),
                    'Content-Type' => self::MEDIA_TYPE,
                ],
                'body' => json_encode($appointment->toApiPayload()),
            ]
        );

        $appointmentId = trim((string) $response->getBody());

        if ($appointmentId === '') {
            throw new ValidationException('VinSolutions did not return an appointment id');
        }

        return $appointmentId;
    }

    /**
     * Marks the appointment shown: VinSolutions' funnel counts COMPLETED as "Appointments Shown".
     */
    public function complete(string $accessToken, int $dealerId, string $appointmentId): void
    {
        $this->setOutcome(
            $accessToken,
            $dealerId,
            $appointmentId,
            'Complete'
        );
    }

    public function markMissed(string $accessToken, int $dealerId, string $appointmentId): void
    {
        $this->setOutcome(
            $accessToken,
            $dealerId,
            $appointmentId,
            'Missed'
        );
    }

    /**
     * The VinConnect app sends these with an empty JSON body and the dealer in the query.
     */
    private function setOutcome(
        string $accessToken,
        int $dealerId,
        string $appointmentId,
        string $outcome
    ): void {
        $this->client->put(
            self::APPOINTMENT_URL . '/id/' . rawurlencode($appointmentId) . '/' . $outcome,
            [
                'headers' => [
                    ...$this->headers($accessToken, self::MEDIA_TYPE),
                    'Content-Type' => 'application/json',
                ],
                'query' => ['dealerId' => $dealerId],
                'body' => '{}',
            ]
        );
    }
}
