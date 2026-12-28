<?php

declare(strict_types=1);

namespace Tests\Connectors\Traits;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\PhoneCalls\PhoneCallClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Event\Events\Actions\CreateEventAction;
use Kanvas\Event\Events\DataTransferObject\Event as EventData;
use Kanvas\Event\Events\Enums\EventTypeEnum;
use Kanvas\Event\Events\Models\Event;
use Kanvas\Event\Events\Models\EventCategory;
use Kanvas\Event\Events\Models\EventType;
use Kanvas\Event\Support\Setup;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use Mockery;
use Mockery\MockInterface;

trait CreatesVinSolutionAppointmentLead
{
    protected function makeVinSolutionMappedLead(
        ?string $vinLeadId = '700200300',
        ?string $contactId = '800200300',
        bool $withSession = true
    ): Lead {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $people = People::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $lead = Lead::factory()
            ->withUserId(Users::factory()->create()->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $lead->people_id = $people->getId();
        // The factory's owner is user 1, and tests running in parallel give that user a VinSolutions id.
        $lead->leads_owner_id = $lead->users_id;
        $lead->saveQuietly();
        $lead->refresh();

        $company->set(ConfigurationEnum::COMPANY->value, '50010');
        $lead->user->set(ConfigurationEnum::getUserKey($company, $lead->user), '60020');

        if ($vinLeadId !== null) {
            $lead->set(CustomFieldEnum::LEADS->value, $vinLeadId);
        }

        if ($contactId !== null) {
            $people->set(CustomFieldEnum::CONTACT->value, $contactId);
        }

        if ($withSession) {
            $company->set(ConfigurationEnum::SESSION_COOKIES->value, 'ASP.NET_SessionId=x; .ASPXAUTH=y');
        } else {
            $company->del(ConfigurationEnum::SESSION_COOKIES->value);
        }

        return $lead;
    }

    /**
     * An appointment made in Kanvas: no CRM pull wrote it, and it carries no CRM id.
     */
    protected function makeAppointmentBookedInKanvas(Lead|People $attendee, string $startsAtUtc): Event
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $start = Carbon::parse($startsAtUtc);
        $end = $start->copy()->addMinutes(30);

        if (! EventCategory::fromApp($app)->fromCompany($company)->where('is_default', 1)->exists()) {
            new Setup($app, $user, $company)->run();
        }

        $type = EventType::fromApp($app)
            ->fromCompany($company)
            ->where('name', EventTypeEnum::APPOINTMENT->value)
            ->firstOrFail();

        $data = EventData::from(
            $app,
            $user,
            $company,
            [
                'name' => 'Appointment',
                'description' => 'Appointment',
                'slug' => uniqid('booked-appointment-'),
                'resource' => $attendee,
                'type_id' => $type->getId(),
                'dates' => [
                    [
                        'date' => $start->toDateString(),
                        'start_time' => $start->format('H:i'),
                        'end_time' => $end->format('H:i'),
                    ],
                ],
                'start_at' => $start->toIso8601String(),
                'end_at' => $end->toIso8601String(),
            ]
        );

        return new CreateEventAction($data)->disableWorkflow()->withoutNotifications()->execute();
    }

    protected function vinSolutionSessionReturning(string $token = 'token-xyz'): SessionTokenService
    {
        $session = Mockery::mock(SessionTokenService::class);
        $session->shouldReceive('withAccessToken')->andReturnUsing(fn (callable $call) => $call($token));

        return $session;
    }

    /**
     * A phone-call client whose draft is the one VinSolutions opens for the mapped lead.
     */
    protected function vinSolutionCallClientWithDraft(): MockInterface&PhoneCallClient
    {
        $client = Mockery::mock(PhoneCallClient::class);
        $client->shouldReceive('getDraft')
            ->once()
            ->with(
                'token-xyz',
                50010,
                800200300,
                700200300
            )
            ->andReturn([
                'EntityID' => 700200300,
                'EntityTypeID' => 2,
                'Type' => 0,
                'CompleteTask' => false,
                'CustomerContactedCode' => null,
                'Note' => null,
                'NumberDialed' => null,
                'PhoneNumbers' => [['Type' => 3, 'Number' => '8095550101']],
            ]);

        return $client;
    }
}
