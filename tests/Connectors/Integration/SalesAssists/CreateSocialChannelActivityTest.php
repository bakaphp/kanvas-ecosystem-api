<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssists;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Connectors\SalesAssist\Activities\CreateSocialChannelActivity;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\Connectors\Traits\RegistersInternalIntegration;
use Tests\TestCase;

final class CreateSocialChannelActivityTest extends TestCase
{
    use DatabaseTransactions;
    use RegistersInternalIntegration;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'social', 'intelligence', 'workflow'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerInternalIntegration();
    }

    public function testTheCompanysOwnAgentOpensTheChannelsEvenWhenInactive(): void
    {
        $lead = $this->lead();
        $agent = $this->agent($lead->company, ['is_active' => false]);

        $result = $this->runActivity($lead, $agent);

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertContains('Sms ' . $lead->getId(), $lead->socialChannels()->pluck('name')->all());
    }

    public function testAnotherCompanysAgentOpensNothing(): void
    {
        $lead = $this->lead();
        $foreign = $this->agent(Companies::factory()->create());
        app()->instance(AppKey::class, new AppKey());
        unset(app()[CompaniesBranches::class]);

        $result = $this->runActivity($lead, $foreign);

        $this->assertStringContainsString('is not an agent of this company', $result['message'] ?? '');
        $this->assertNotContains('Sms ' . $lead->getId(), $lead->socialChannels()->pluck('name')->all());
        $this->assertFalse($lead->aiSession()->where('agents_id', $foreign->getId())->exists());
    }

    private function runActivity(Lead $lead, Agent $agent): array
    {
        $activity = new CreateSocialChannelActivity(
            0,
            now()->toDateTimeString(),
            StoredWorkflow::make(),
            []
        );

        return $activity->execute($lead, app(Apps::class), ['agent_id' => $agent->getId()]);
    }

    private function agent(Companies $company, array $attributes = []): Agent
    {
        return Agent::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => auth()->user()->getId(), ...$attributes]);
    }

    private function lead(): Lead
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        $people = People::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();
        $people->addCellPhone('202' . random_int(2000000, 9999999));

        return Lead::factory()
            ->withUserId($user->getId())
            ->withAppAndCompany($app->getId(), $company->getId())
            ->withPeopleId($people->getId())
            ->create();
    }
}
