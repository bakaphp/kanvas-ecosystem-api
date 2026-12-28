<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Enums\LeadAttemptFormatEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadSource;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\LeadIntentAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\LeadIntentTool as NeuronLeadIntentTool;
use Kanvas\Intelligence\Tools\LeadIntentTool;
use PHPUnit\Framework\Attributes\Group;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;

/**
 * Serial: the switch is a company setting, written to Redis for every paratest process at once.
 */
#[Group('serial')]
class LeadIntentAgentToolTest extends TestCase
{
    private Apps $kanvasApp;
    private Companies $company;
    private Lead $lead;
    private mixed $adfSourcesBefore;
    private mixed $switchBefore;

    /** @var list<int> */
    private array $createdAgentIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();
        $this->adfSourcesBefore = $this->company->get('adf_sources');
        $this->switchBefore = $this->company->get(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value);
        $this->lead = $this->leadMappedBySource();
    }

    protected function tearDown(): void
    {
        $this->restoreSetting('adf_sources', $this->adfSourcesBefore);
        $this->restoreSetting(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value, $this->switchBefore);
        Agent::query()->whereIn('id', $this->createdAgentIds)->update(['is_deleted' => 1]);

        parent::tearDown();
    }

    private function restoreSetting(string $key, mixed $value): void
    {
        if ($value === null) {
            $this->company->del($key);

            return;
        }

        $this->company->set($key, $value);
    }

    public function testTheAgentAnswersTheIntentWhenTheCompanyTurnsItOn(): void
    {
        $this->company->set(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value, true);
        $this->leadIntentAgent();
        LeadAttempt::create([
            'companies_id' => $this->company->getId(),
            'apps_id' => $this->kanvasApp->getId(),
            'leads_id' => $this->lead->getId(),
            'source' => 'vinsolution',
            'format' => LeadAttemptFormatEnum::ADF,
            'processed' => 1,
            'request' => ['raw' => '<adf><comments>Trade my car</comments></adf>'],
            'header' => [],
        ]);
        $provider = $this->answerWith(
            '```json' . "\n"
            . '{"lead_intent": "VALUE_MY_TRADE", "intent_completion_status": "Complete"}'
            . "\n" . '```'
        );

        $intent = new LeadIntentTool($this->lead)->execute();

        $this->assertSame(
            ['lead_intent' => 'VALUE_MY_TRADE', 'intent_completion_status' => 'Complete'],
            $intent
        );
        $this->assertStringContainsString(
            'Classify the lead from the prompt on the record.',
            (string) $provider->instructions
        );

        $question = (string) end(FakeNeuronProvider::$lastMessages)->getContent();
        $this->assertStringContainsString('"source":"Contact Us"', $question);
        $this->assertStringContainsString('"sub_source":"Website"', $question);
        $this->assertStringContainsString('"raw":"<adf><comments>Trade my car<\\/comments><\\/adf>"', $question);
    }

    public function testTheAgentToolCarriesTheAgentAnswer(): void
    {
        $this->company->set(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value, true);
        $this->leadIntentAgent();
        $this->answerWith('{"lead_intent": "CREDIT_APP", "intent_completion_status": "Incomplete"}');

        $intent = new NeuronLeadIntentTool()
            ->withContext($this->kanvasApp, $this->company, auth()->user())
            ->__invoke($this->lead->getId());

        $this->assertSame('CREDIT_APP', $intent['lead_intent']);
        $this->assertSame('Incomplete', $intent['intent_completion_status']);
    }

    public function testTheSourceMappingAnswersWhileTheSettingIsOff(): void
    {
        $this->leadIntentAgent();
        $this->answerWith('{"lead_intent": "VALUE_MY_TRADE", "intent_completion_status": "Complete"}');

        $intent = new LeadIntentTool($this->lead)->execute();

        $this->assertSame('General Inquiry', $intent['lead_intent']);
        $this->assertSame('New', $intent['intent_completion_status']);
    }

    public function testTheSourceMappingAnswersWhenTheCompanyHasNoLeadIntentAgent(): void
    {
        $this->company->set(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value, true);

        $intent = new LeadIntentTool($this->lead)->execute();

        $this->assertSame('General Inquiry', $intent['lead_intent']);
        $this->assertSame('New', $intent['intent_completion_status']);
    }

    public function testTheSourceMappingAnswersWhenTheAgentDoesNotAnswerWithTheFields(): void
    {
        $this->company->set(ConfigurationEnum::USE_AGENT_LEAD_INTENT_TOOL->value, true);
        $this->leadIntentAgent();
        $this->answerWith('The customer wants to trade a car in.');

        $intent = new LeadIntentTool($this->lead)->execute();

        $this->assertSame('General Inquiry', $intent['lead_intent']);
        $this->assertSame('New', $intent['intent_completion_status']);
    }

    private function answerWith(string $answer): FakeNeuronProvider
    {
        $provider = new FakeNeuronProvider($answer);
        $this->app->instance(LeadIntentAgent::PROVIDER_BINDING, $provider);

        return $provider;
    }

    private function leadIntentAgent(): Agent
    {
        $type = AgentType::factory()->withAppId($this->kanvasApp->getId())->create([
            'provider' => 'neuron',
            'handler' => LeadIntentAgent::class,
        ]);

        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'role' => [
                    'background' => 'Classify the lead from the prompt on the record.',
                    'steps' => 'Read the lead.',
                    'output' => 'Answer with lead_intent and intent_completion_status.',
                ],
            ]);
        $this->createdAgentIds[] = $agent->getId();

        return $agent;
    }

    private function leadMappedBySource(): Lead
    {
        $leadType = LeadType::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'name' => 'Contact Us',
            'description' => 'Test Description',
            'is_active' => 1,
        ]);
        $leadSource = LeadSource::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'name' => 'Contact Us',
            'description' => 'Test Description',
            'is_active' => 1,
            'leads_types_id' => $leadType->id,
        ]);
        $this->company->set('adf_sources', [
            [
                'Source' => 'Contact Us',
                'Sub_Source' => 'Website',
                'Backend' => 'General Inquiry',
                'Default_Completion_Status' => 'New',
            ],
        ]);

        $lead = Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $lead->set('sub_source', 'Website');
        $lead->leads_types_id = $leadType->id;
        $lead->leads_sources_id = $leadSource->id;
        $lead->saveOrFail();

        return $lead;
    }
}
