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
     * No UserId on purpose: with one, only the appointments held under that rep come back, and a dealer
     * whose BDC books for its salespeople holds almost none under the lead's own rep. The list is then
     * the customer's, across every lead they have had. limit is the literal "(page,size)" string.
     * Items read back under other names than the create payload: startTimeUtc/endTimeUtc, status
     * ACTIVE|CANCELLED|COMPLETED|MISSED, purpose "SALES_APPOINTMENT", lead.id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAppointments(
        string $accessToken,
        int $dealerId,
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
                    'CustomerId' => $customerId,
                    'limit' => '(' . $pageNumber . ',' . $pageSize . ')',
                ],
            ]
        );

        $data = json_decode((string) $response->getBody(), true);
        $items = is_array($data) ? ($data['items'] ?? null) : null;

        if (is_array($items)) {
            // A full page may be a cut list, and the lead's appointment could be on the next one.
            if ($failIfUnreadable && count($items) >= $pageSize) {
                throw new ValidationException('VinSolutions appointment list does not fit in one page');
            }

            return $items;
        }

        // A caller deciding no-shows from this list cannot take a body it could not read for an empty
        // one. A zero count with no list is still an answer.
        $answeredNone = is_array($data) && in_array($data['count'] ?? null, [0, '0'], true);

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
