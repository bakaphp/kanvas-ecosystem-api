<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Elead\Actions\PullLeadAction;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\Elead\Support\EleadCache;
use Kanvas\Guild\Leads\Actions\BackfillLeadConnectedStatusAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Tests\TestCase;

/**
 * "Contacted" is two facts with a field each: what the CRM says, and whether the customer wrote
 * back through Engage. The old single field stays, untouched by the new ones.
 */
final class LeadConnectedStatusTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'ecosystem'];

    public function testALeadNobodyAskedAboutIsConnectedNowhere(): void
    {
        $lead = $this->lead();

        $this->assertFalse($lead->isConnectedOnCrm());
        $this->assertFalse($lead->isConnectedOnEngage());
        $this->assertNull($lead->get(ConfigurationEnum::CONNECTED_CRM->value));
        $this->assertNull($lead->get(ConfigurationEnum::CONNECTED_ENGAGE->value));
    }

    public function testTheCrmAnswerIsStoredEitherWayAndFollowsTheCrm(): void
    {
        $lead = $this->lead();

        $lead->setConnectedOnCrm(false);
        $this->assertNotNull(
            $lead->get(ConfigurationEnum::CONNECTED_CRM->value),
            'a no is an answer, not a missing field'
        );
        $this->assertFalse($lead->isConnectedOnCrm());

        $lead->setConnectedOnCrm(true);
        $this->assertTrue($lead->isConnectedOnCrm());
        $this->assertFalse($lead->isConnectedOnEngage());
    }

    public function testACustomerReplyMarksEngageOnly(): void
    {
        $lead = $this->lead();

        $this->assertTrue($lead->markConnectedOnEngage(), 'the first reply');
        $this->assertFalse($lead->markConnectedOnEngage(), 'a later one');

        $this->assertTrue($lead->isConnectedOnEngage());
        $this->assertFalse($lead->isConnectedOnCrm());
        $this->assertFalse($lead->hasBeenContacted(), 'the deprecated field is not written by the new ones');
    }

    public function testTheDeprecatedFieldStillReadsAndWrites(): void
    {
        $lead = $this->lead();

        $lead->setContactStatus(LeadGroupStatusEnum::WAITING);
        $this->assertFalse($lead->hasBeenContacted());

        $lead->setContactStatus(LeadGroupStatusEnum::CONTACTED);
        $this->assertTrue($lead->hasBeenContacted());
        $this->assertFalse($lead->isConnectedOnCrm());
    }

    public function testELeadWritesTheCrmAnswerOnEveryPullAndLeavesTheDeprecatedFieldContacted(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $lead = $this->lead();
        $opportunityId = (string) Str::uuid();
        $lead->set(CustomFieldEnum::OPPORTUNITY_ID->value, $opportunityId);
        $cache = new EleadCache($app, $company);
        $pull = new PullLeadAction($app, $company, auth()->user());

        $cache->set('agent_reached_out', $opportunityId, ['value' => true]);
        $pull->setContactStatus($lead, 'any');
        $this->assertTrue($lead->isConnectedOnCrm());
        $this->assertTrue($lead->hasBeenContacted());

        $cache->set('agent_reached_out', $opportunityId, ['value' => false]);
        $pull->setContactStatus($lead, 'any');
        $this->assertFalse($lead->isConnectedOnCrm(), 'the CRM is asked again and its no replaces the yes');
        $this->assertTrue($lead->hasBeenContacted(), 'the deprecated field never goes back');
    }

    public function testTheBackfillReadsWhatOlderLeadsAlreadySay(): void
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();
        $wroteIn = $this->lead();
        $wroteIn->set(ConfigurationEnum::IS_ENGAGEMENT->value, true);
        $contacted = $this->lead();
        $contacted->setContactStatus(LeadGroupStatusEnum::CONTACTED);
        $crmSaidNo = $this->lead();
        $crmSaidNo->setContactStatus(LeadGroupStatusEnum::CONTACTED);
        $crmSaidNo->setConnectedOnCrm(false);
        $silent = $this->lead();
        $silent->setContactStatus(LeadGroupStatusEnum::WAITING);

        $dry = new BackfillLeadConnectedStatusAction($app, $company, dryRun: true)->execute();
        $this->assertGreaterThanOrEqual(1, $dry['engage']);
        $this->assertFalse($wroteIn->isConnectedOnEngage(), 'a dry run writes nothing');

        new BackfillLeadConnectedStatusAction($app, $company)->execute();
        $this->assertTrue($wroteIn->isConnectedOnEngage());
        $this->assertFalse($contacted->isConnectedOnCrm(), 'the CRM field is copied only when asked for');

        new BackfillLeadConnectedStatusAction($app, $company, crmFromDeprecatedField: true)->execute();
        $this->assertTrue($contacted->isConnectedOnCrm());
        $this->assertFalse($crmSaidNo->isConnectedOnCrm(), 'an answer the CRM already gave is kept');
        $this->assertFalse($silent->isConnectedOnCrm());
        $this->assertFalse($silent->isConnectedOnEngage());
    }

    private function lead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), auth()->user()->getCurrentCompany()->getId())
            ->create();
    }
}
