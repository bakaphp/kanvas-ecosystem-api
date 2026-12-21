<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Appointments;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PullAppointmentsAction;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Event\Appointments\Contracts\AppointmentOutcomeProvider;
use Kanvas\Event\Appointments\DataTransferObject\ShowroomVisit;
use Kanvas\Event\Appointments\Exceptions\AppointmentOutcomeUnavailableException;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Throwable;

class VinSolutionAppointmentOutcomeProvider implements AppointmentOutcomeProvider
{
    public function __construct(
        protected AppointmentClient $appointments = new AppointmentClient(),
        protected ShowroomVisitClient $visits = new ShowroomVisitClient(),
    ) {
    }

    /**
     * The appointment list is read per rep and customer, which only a lead names: a person is read
     * through their most recent lead. A VinSolutions appointment reaches an Event only through a lead,
     * so a person with none has nothing there to refresh, and their visit alone decides.
     */
    public function refresh(Lead|People $attendee): void
    {
        $lead = $attendee instanceof Lead ? $attendee : $attendee->leads()->first();

        if ($lead === null) {
            return;
        }

        new PullAppointmentsAction($lead, $this->appointments, strict: true)->execute();
    }

    public function showroomVisits(
        AppInterface $app,
        Companies $company,
        CarbonInterface $from,
        CarbonInterface $to
    ): array {
        $dealerId = self::dealerIdOf($company);
        $timezone = $company->getTimezoneOrUtc();

        // The log takes whole days in the dealer's own timezone, which the company's may not be (one with
        // none set reads as UTC). A day wider each side, cut back to the two instants, answers the same
        // either way.
        try {
            $rows = $this->visits->visits(
                new SessionTokenService($app, $company)->cookies(),
                $dealerId,
                $from->copy()->setTimezone($timezone)->subDay(),
                $to->copy()->setTimezone($timezone)->addDay()
            );
        } catch (AppointmentOutcomeUnavailableException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AppointmentOutcomeUnavailableException($e->getMessage(), 0, $e);
        }

        $visits = [];

        // A row we cannot name would read as nobody came, and turn a visitor into a no-show.
        foreach ($rows as $row) {
            if (is_array($row) && ! self::startedBetween($row, $from, $to)) {
                continue;
            }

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

    public function visitorOf(Lead|People $attendee): ?ShowroomVisit
    {
        $lead = $attendee instanceof Lead ? $attendee : null;
        $people = $attendee instanceof People ? $attendee : $attendee->people;

        $visitor = new ShowroomVisit(
            customerId: Str::trimToNull((string) $people?->get(CustomFieldEnum::CONTACT->value)),
            leadId: Str::trimToNull((string) $lead?->get(CustomFieldEnum::LEADS->value)),
        );

        return $visitor->customerId === null && $visitor->leadId === null ? null : $visitor;
    }

    public function markShown(Event $appointment): void
    {
        $this->withAppointment(
            $appointment,
            fn (string $token, int $dealerId, string $id) => $this->appointments->complete($token, $dealerId, $id)
        );
    }

    public function markMissed(Event $appointment): void
    {
        $this->withAppointment(
            $appointment,
            fn (string $token, int $dealerId, string $id) => $this->appointments->markMissed($token, $dealerId, $id)
        );
    }

    /**
     * An appointment booked in Kanvas and never pushed has no VinSolutions id: there is nothing to mark.
     *
     * @param callable(string, int, string): void $call
     */
    private function withAppointment(Event $appointment, callable $call): void
    {
        $id = Str::trimToNull((string) $appointment->get(CustomFieldEnum::APPOINTMENT_ID->value));

        if ($id === null) {
            return;
        }

        $dealerId = self::dealerIdOf($appointment->company);

        new SessionTokenService($appointment->app, $appointment->company)->withAccessToken(
            fn (string $token) => $call($token, $dealerId, $id)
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
     * A row whose start cannot be read stays in: a visit counted from the day beside is the safe mistake.
     *
     * @param array<string, mixed> $row
     */
    private static function startedBetween(array $row, CarbonInterface $from, CarbonInterface $to): bool
    {
        $startedAt = $row['timing']['startUtc'] ?? null;

        if (! is_string($startedAt) || $startedAt === '') {
            return true;
        }

        try {
            return Carbon::parse($startedAt, 'UTC')->betweenIncluded($from, $to);
        } catch (InvalidFormatException) {
            return true;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function visitFrom(array $row): ShowroomVisit
    {
        $customer = is_array($row['customer'] ?? null) ? $row['customer'] : [];

        return new ShowroomVisit(
            customerId: self::idOrNull($customer['globalCustomerId'] ?? null),
            leadId: self::idOrNull($row['leadId'] ?? null),
        );
    }

    /**
     * The log writes an id it does not have as 0, as it does for every row's `customer.customerId`.
     */
    private static function idOrNull(mixed $id): ?string
    {
        return is_numeric($id) && (int) $id > 0 ? (string) (int) $id : null;
    }
}
