<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SetLeadAiModeTool;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class SetLeadAiModeToolTest extends TestCase
{
    use DatabaseTransactions;
    use ReadsLeadNotes;

    protected $connectionsToTransact = [null, 'crm', 'social', 'ecosystem', 'intelligence'];

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function testOffSilencesTheAgentAndTheFollowUpOnTheLead(): void
    {
        $lead = $this->seedLead();
        $this->assertFalse($lead->isAiMuted());

        $result = $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'off');

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertSame(IntelligenceModeEnum::IDLE->value, $result['mode']);
        $this->assertFalse($result['follow_up_enabled']);

        $lead->refresh();
        $this->assertTrue($lead->isAiMuted());
        $this->assertFalse($lead->canRunAiAgent());
        $this->assertTrue((bool) $lead->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value));
        $this->assertTrue(new LeadFollowUpEligibilityService()->aiFollowUpDisabled($lead));
        $this->assertNotNull(new LeadFollowUpEligibilityService()->pausedReason($lead));

        $event = $this->ledger($lead, 'lead.ai_mode.set');
        $this->assertNotNull($event);
        $this->assertSame(IntelligenceModeEnum::IDLE->value, $event->payload['mode']);
        $this->assertSame($this->user()->getId(), $event->payload['by_users_id']);
    }

    public function testSomeoneWhoNeitherOwnsTheLeadNorAdministersIsRefused(): void
    {
        $lead = $this->seedLead();
        $stranger = Users::factory()->create();

        $result = $this->tool($stranger)->__invoke(lead_id: $lead->getId(), mode: 'off');

        $this->assertSame('denied', $result['outcome']);
        $this->assertFalse($result['success']);
        $this->assertFalse($lead->refresh()->isAiMuted());
        $this->assertNull($this->ledger($lead, 'lead.ai_mode.set'));
    }

    public function testARegistryToolCreditsTheRequestingHuman(): void
    {
        $lead = $this->seedLead();
        $agentUser = Users::factory()->create();

        $result = $this->tool($agentUser)
            ->forRequestingUser($this->user())
            ->__invoke(lead_id: $lead->getId(), mode: 'off');

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertSame($this->user()->getId(), $this->ledger($lead, 'lead.ai_mode.set')->payload['by_users_id']);
    }

    public function testFullOnTakesTheOffBack(): void
    {
        $lead = $this->seedLead();
        $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'off');

        $result = $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'full_on');

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertSame(IntelligenceModeEnum::FULL_ON->value, $result['mode']);
        $this->assertFalse($lead->refresh()->isAiMuted());
        $this->assertSame(
            IntelligenceModeEnum::IDLE->value,
            $this->ledger($lead, 'lead.ai_mode.set')->payload['previous_mode'],
        );
    }

    public function testSupportIsPinnedAsThePersonsChoice(): void
    {
        $lead = $this->seedLead();

        $result = $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'Support');

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertTrue($lead->refresh()->isAiSupport());
        $this->assertFalse($lead->isAiMuted());
    }

    public function testTheSameModeTwiceChangesNothing(): void
    {
        $lead = $this->seedLead();
        $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'off');

        $again = $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'off');

        $this->assertSame('noop', $again['outcome']);
        $this->assertTrue($lead->refresh()->isAiMuted());
    }

    /**
     * An unpinned lead can resolve to off from its type's after-hours default; a person asking for
     * off must still pin it, or the agent speaks again when the company opens.
     */
    public function testAnUnpinnedLeadAlreadyReadingOffIsStillPinned(): void
    {
        $lead = $this->seedLead();
        $lead->set(ConfigurationEnum::AI_MODE->value, IntelligenceModeEnum::IDLE->value);

        $result = $this->tool($this->user())->__invoke(lead_id: $lead->getId(), mode: 'off');

        $this->assertSame('ok', $result['outcome'], json_encode($result));
        $this->assertTrue((bool) $lead->refresh()->get(LeadConfigurationEnum::AI_MODE_IS_MANUAL->value));
    }

    public function testBadArgumentsAreNamed(): void
    {
        $lead = $this->seedLead();
        $tool = $this->tool($this->user());

        $this->assertSame('invalid_args', $tool->__invoke(lead_id: $lead->getId(), mode: 'paused')['outcome']);
        $this->assertSame('error', $tool->__invoke(lead_id: 999999999, mode: 'off')['status']);
        $this->assertFalse($lead->refresh()->isAiMuted());
    }

    private function tool(Users $actor): SetLeadAiModeTool
    {
        return new SetLeadAiModeTool()->withContext(app(Apps::class), $this->company(), $actor);
    }

    private function user(): Users
    {
        return auth()->user();
    }

    private function company(): Companies
    {
        return $this->user()->getCurrentCompany();
    }

    private function seedLead(): Lead
    {
        return Lead::factory()
            ->withAppAndCompany(app(Apps::class)->getId(), $this->company()->getId())
            ->create(['leads_owner_id' => $this->user()->getId()]);
    }

    private function ledger(Lead $lead, string $eventType): ?Event
    {
        return Event::query()
            ->where('apps_id', app(Apps::class)->getId())
            ->where('event_type', $eventType)
            ->where('source_entity_id', $lead->getId())
            ->latest('id')
            ->first();
    }
}
