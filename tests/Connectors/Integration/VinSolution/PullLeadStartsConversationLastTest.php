<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Actions\PullLeadAction;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadType;
use Override;
use Tests\TestCase;

final class PullLeadStartsConversationLastTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'social'];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    #[Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testTheFirstMessageStartsAfterEverythingIsRead(): void
    {
        $lead = $this->internetLead();
        $steps = $this->pull($lead, createdAt: now()->subMinute(), minutesReading: 0);

        $this->assertSame(
            ['co-buyer', 'vehicle', 'trade-in', 'crm read', 'crm read', 'conversation'],
            $steps
        );
        $this->assertNotNull($lead->fresh()->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    public function testASlowCrmDoesNotMakeANewLeadTooOldForItsFirstMessage(): void
    {
        $lead = $this->internetLead();
        $this->pull($lead, createdAt: now()->subMinutes(2), minutesReading: 10);

        $this->assertNotNull($lead->fresh()->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    public function testAnOldLeadStillGetsNoFirstMessage(): void
    {
        $lead = $this->internetLead();
        $this->pull($lead, createdAt: now()->subHours(2), minutesReading: 0);

        $this->assertNull($lead->fresh()->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    /**
     * @return list<string> the steps in the order they ran
     */
    private function pull(Lead $lead, Carbon $createdAt, int $minutesReading): array
    {
        $action = new class ($lead->app, $lead->company, auth()->user()) extends PullLeadAction {
            /** @var list<string> */
            public array $steps = [];
            public int $minutesReading = 0;

            public function run(Lead $lead, array $currentLead): void
            {
                $this->readDetailsThenStartConversation(
                    new Dealer(1, 'Dealer', 'City', 'State'),
                    new User([
                        'UserId' => 1,
                        'UserGroup' => null,
                        'UserTypes' => [],
                        'EmailAddress' => 'rep@kanvas.dev',
                        'FullName' => 'Rep',
                        'FirstName' => 'Rep',
                        'LastName' => 'Rep',
                        'IlmAccess' => 'Rep',
                    ]),
                    $lead,
                    $currentLead,
                    true
                );
            }

            #[Override]
            protected function addCoBuyerParticipant(
                Dealer $vinCompany,
                User $user,
                Lead $lead,
                array $currentLead
            ): void {
                $this->steps[] = 'co-buyer';
                Carbon::setTestNow(now()->addMinutes($this->minutesReading));
            }

            #[Override]
            protected function setVehicleOfInterest(
                Dealer $vinCompany,
                User $user,
                Lead $lead,
                array $currentLead
            ): void {
                $this->steps[] = 'vehicle';
            }

            #[Override]
            protected function setTradeInVehicle(
                Dealer $vinCompany,
                User $user,
                Lead $lead,
                array $currentLead
            ): void {
                $this->steps[] = 'trade-in';
            }

            #[Override]
            protected function bestEffort(callable $step): void
            {
                $this->steps[] = 'crm read';
            }

            #[Override]
            protected function setCommunicationChannel(Lead $lead, array $currentLead, Carbon $pulledAt): void
            {
                $this->steps[] = 'conversation';
                parent::setCommunicationChannel($lead, $currentLead, $pulledAt);
            }
        };
        $action->minutesReading = $minutesReading;
        $action->run($lead, ['CreatedUtc' => $createdAt->toIso8601String()]);

        return $action->steps;
    }

    private function internetLead(): Lead
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $type = LeadType::firstOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'name' => 'INTERNET',
            ],
            [
                'description' => 'INTERNET',
                'is_active' => 1,
            ]
        );
        $lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create();
        $lead->leads_types_id = $type->getId();
        $lead->saveQuietly();

        return $lead->refresh();
    }
}
