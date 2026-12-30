<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\ELead;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\Elead\Events\LeadBannerReadyEvent;
use Kanvas\Connectors\Elead\Handlers\ELeadHandler;
use Kanvas\Connectors\Elead\Workflow\PushParticipantActivity;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;
use Workflow\Models\StoredWorkflow;

/**
 * Serial: the eLead subscription is a company setting, kept in the Redis every process shares.
 */
#[Group('serial')]
final class PushParticipantActivityTest extends TestCase
{
    use DatabaseTransactions;
    use HasIntegrationCompany;

    protected $connectionsToTransact = [null, 'crm', 'workflow', 'social', 'inventory'];

    private Companies $company;
    private mixed $previousSubscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = auth()->user()->getCurrentCompany();
        $this->previousSubscription = $this->company->get(CustomFieldEnum::COMPANY->value);
        $this->company->set(CustomFieldEnum::COMPANY->value, 'TEST-SUBSCRIPTION');
        $this->setIntegration(
            app(Apps::class),
            IntegrationsEnum::ELEAD,
            ELeadHandler::class,
            $this->company,
            auth()->user()
        );
    }

    protected function tearDown(): void
    {
        $this->previousSubscription === null
            ? $this->company->del(CustomFieldEnum::COMPANY->value)
            : $this->company->set(CustomFieldEnum::COMPANY->value, $this->previousSubscription);

        parent::tearDown();
    }

    public function testAnAddedParticipantRaisesTheCoBuyerBanner(): void
    {
        $this->assertAddingAParticipantRaisesTheBanner($this->lead());
    }

    public function testAParticipantAddedToAClosedLeadRaisesTheCoBuyerBanner(): void
    {
        $lead = $this->lead();
        $lead->close();
        $this->assertFalse($lead->fresh()->isOpen());

        $this->assertAddingAParticipantRaisesTheBanner($lead);
    }

    private function assertAddingAParticipantRaisesTheBanner(Lead $lead): void
    {
        $people = People::factory()
            ->withAppId($lead->apps_id)
            ->withCompanyId($lead->companies_id)
            ->create();
        $participant = $lead->addCoBuyerParticipant($people);
        Event::fake([LeadBannerReadyEvent::class]);

        new PushParticipantActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        )->execute($participant, app(Apps::class), []);

        $this->assertSame($people->getId(), $lead->fresh()->get('cobuyer-customer-imported')['id']);
        Event::assertDispatchedTimes(LeadBannerReadyEvent::class, 1);
        Event::assertDispatched(
            LeadBannerReadyEvent::class,
            fn (LeadBannerReadyEvent $event): bool => $event->leadUuid === (string) $lead->uuid
                && $event->action === 'cobuyer-imported'
        );
    }

    private function lead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company->getId())
            ->create();
    }
}
