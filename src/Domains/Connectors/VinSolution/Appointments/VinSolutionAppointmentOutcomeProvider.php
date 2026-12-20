<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Appointments;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Carbon\CarbonInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PullAppointmentsAction;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Leads\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Guild\Leads\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Guild\Leads\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Guild\Leads\Models\Lead;
use Throwable;

class VinSolutionAppointmentOutcomeProvider implements AppointmentOutcomeProvider
{
    public function __construct(
        protected AppointmentClient $appointments = new AppointmentClient(),
        protected ShowroomVisitClient $visits = new ShowroomVisitClient(),
    ) {
    }

    public function appointmentIdField(): string
    {
        return CustomFieldEnum::APPOINTMENT_ID->value;
    }

    public function refresh(Lead $lead): void
    {
        new PullAppointmentsAction($lead, $this->appointments, strict: true)->execute();
    }

    public function showroomVisits(
        AppInterface $app,
        Companies $company,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $dealerId = self::dealerIdOf($company);

        try {
            $rows = new SessionTokenService($app, $company)->withAccessToken(
                fn (string $token): array => $this->visits->visits(
                    $token,
                    $dealerId,
                    $from,
                    $to
                )
            );
        } catch (AppointmentOutcomeUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AppointmentOutcomeUnavailableException($e->getMessage(), 0, $e);
        }

        $visits = [];

        // A row we cannot name would read as nobody came, and turn a visitor into a no-show.
        foreach ($rows as $row) {
            $visit = is_array($row) ? self::visitFrom($row) : null;

            if ($visit === null || ($visit->customerId === null && $visit->leadId === null)) {
                throw new AppointmentOutcomeUnavailableException(
                    'A VinSolutions visit row carries no customer or lead id'
                );
            }

            $visits[] = $visit;
        }

        return $visits;
    }

    public function visitorOf(Lead $lead): ?ShowroomVisit
    {
        $visitor = new ShowroomVisit(
            customerId: Str::trimToNull((string) $lead->people?->get(CustomFieldEnum::CONTACT->value)),
            leadId: Str::trimToNull((string) $lead->get(CustomFieldEnum::LEADS->value)),
        );

        return $visitor->customerId === null && $visitor->leadId === null ? null : $visitor;
    }

    public function markShown(Event $appointment): void
    {
        $this->withDealer(
            $appointment,
            fn (string $token, int $dealerId) => $this->appointments->complete(
                $token,
                $dealerId,
                (string) $appointment->get(CustomFieldEnum::APPOINTMENT_ID->value)
            )
        );
    }

    public function markMissed(Event $appointment): void
    {
        $this->withDealer(
            $appointment,
            fn (string $token, int $dealerId) => $this->appointments->markMissed(
                $token,
                $dealerId,
                (string) $appointment->get(CustomFieldEnum::APPOINTMENT_ID->value)
            )
        );
    }

    /**
     * @param callable(string, int): void $call
     */
    private function withDealer(Event $appointment, callable $call): void
    {
        $dealerId = self::dealerIdOf($appointment->company);

        new SessionTokenService($appointment->app, $appointment->company)->withAccessToken(
            fn (string $token) => $call($token, $dealerId)
        );
    }

    private static function dealerIdOf(Companies $company): int
    {
        $dealerId = (int) $company->get(ConfigurationEnum::COMPANY->value);

        if ($dealerId <= 0) {
            throw new AppointmentOutcomeUnavailableException('Company is not linked to a VinSolutions dealer');
        }

        return $dealerId;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function visitFrom(array $row): ShowroomVisit
    {
        $customer = is_array($row['customer'] ?? null) ? $row['customer'] : [];
        $lead = is_array($row['lead'] ?? null) ? $row['lead'] : [];

        $customerId = $customer['customerId'] ?? $customer['id'] ?? $row['customerId'] ?? '';
        $leadId = $row['leadId'] ?? $lead['leadId'] ?? $lead['id'] ?? '';

        return new ShowroomVisit(
            customerId: Str::trimToNull((string) $customerId),
            leadId: Str::trimToNull((string) $leadId),
        );
    }
}
