<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Activities\DescribeMessageFilesActivity;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Providers\KanvasBedrock;
use Kanvas\Intelligence\Agents\Neuron\Stores\EntityRollupMessageStore;
use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Intelligence\Agents\Services\BedrockClientService;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\KanvasActivity;
use Kanvas\Workflow\Models\StoredWorkflow;
use NeuronAI\Chat\Messages\Message as Turn;
use NeuronAI\Providers\ProviderResponse;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;
use Tests\Traits\AttachesMediaToMessage;
use Tests\Traits\MakesLeadConversations;
use Tests\Traits\ManagesAppSettings;

/**
 * An agent reads a conversation as text, so a file is only "seen" through its description. Real case:
 * a salesperson texted a customer a picture of a payment worksheet, the customer answered it, and the
 * sales agent that stepped in had no idea what offer was on the table. Only a file on the message an
 * agent was answering used to be described.
 *
 * Serial: the model and off-switch tests write app settings, which every parallel process reads.
 */
#[Group('serial')]
final class DescribeMessageFilesActivityTest extends TestCase
{
    use AttachesMediaToMessage;
    use DatabaseTransactions;
    use MakesLeadConversations;
    use ManagesAppSettings;

    private const string WORKSHEET = 'a payment worksheet: $450 a month for 72 months, $2,000 down';

    protected $connectionsToTransact = [null, 'crm', 'social', 'intelligence', 'workflow'];

    private Apps $kanvasApp;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->kanvasApp = app(Apps::class);
    }

    public function testAPictureAPersonSentIsDescribedAndTheAgentReadsIt(): void
    {
        $lead = $this->makeLead();
        $this->agent();
        $this->describer(self::WORKSHEET);

        $message = $this->leadMessage($lead, 'Here are the numbers', payload: ['from_human' => true]);
        $file = $this->attachImage($message, 'worksheet.png');

        [$activity, $result] = $this->describe($message);

        $this->assertNull($activity->workflowStatus(), json_encode($result));
        $this->assertSame(
            [$file->getId() => 'Image "worksheet.png": ' . self::WORKSHEET],
            $message->refresh()->getMessage()['attachment_descriptions'],
        );
        $this->assertStringContainsString(
            "Here are the numbers\n[Attachment: Image \"worksheet.png\": " . self::WORKSHEET . ']',
            $this->history($lead),
        );
    }

    public function testAFileIsDescribedOnce(): void
    {
        $lead = $this->makeLead();
        $this->agent();
        $describer = $this->describer(self::WORKSHEET);

        $message = $this->leadMessage($lead, '');
        $this->attachImage($message);

        $this->describe($message);
        [$activity, $result] = $this->describe($message);

        $this->assertSkipped($activity, $result);
        $this->assertSame(1, $describer->calls);
    }

    public function testALaterFileOnTheSameMessageKeepsTheEarlierDescription(): void
    {
        $lead = $this->makeLead();
        $this->agent();
        $describer = $this->describer(self::WORKSHEET);

        $message = $this->leadMessage($lead, '');
        $first = $this->attachImage($message, 'front.png');
        $this->describe($message);

        $second = $this->attachImage($message, 'back.png');
        $this->describe($message);

        $this->assertSame(
            [
                $first->getId() => 'Image "front.png": ' . self::WORKSHEET,
                $second->getId() => 'Image "back.png": ' . self::WORKSHEET,
            ],
            $message->refresh()->getMessage()['attachment_descriptions'],
        );
        $this->assertSame(2, $describer->calls);
    }

    public function testAFileTheAgentSentItselfIsNotDescribed(): void
    {
        $lead = $this->makeLead();
        $this->agent();
        $describer = $this->describer(self::WORKSHEET);

        $message = $this->leadMessage($lead, 'The brochure', fromAgent: true);
        $this->attachImage($message);

        [$activity, $result] = $this->describe($message);

        $this->assertSkipped($activity, $result);
        $this->assertSame(0, $describer->calls);
    }

    public function testAnAppCanTurnFileDescriptionsOff(): void
    {
        $lead = $this->makeLead();
        $this->agent();
        $describer = $this->describer(self::WORKSHEET);
        $this->setAppSettings([AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTIONS->value => 0]);

        $message = $this->leadMessage($lead, 'A post with a picture');
        $this->attachImage($message);

        [$activity, $result] = $this->describe($message);

        $this->assertSkipped($activity, $result);
        $this->assertSame(0, $describer->calls);
    }

    public function testACompanyWithNoAgentPaysForNoDescription(): void
    {
        $describer = $this->describer(self::WORKSHEET);
        $company = Companies::factory()->create(['users_id' => Auth::id(), 'is_active' => 1]);
        $company->associateApp($this->kanvasApp);

        $message = Message::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($company->getId())
            ->create(['message' => ['content' => '']]);
        $this->attachImage($message);

        [$activity, $result] = $this->describe($message);

        $this->assertSkipped($activity, $result);
        $this->assertSame(0, $describer->calls);
    }

    public function testAFileNoModelCouldDescribeIsAFailedRunAndStaysToBeDescribed(): void
    {
        $lead = $this->makeLead();
        $this->agent();
        $this->describer('');

        $message = $this->leadMessage($lead, 'Look at this');
        $file = $this->attachImage($message);

        [$activity] = $this->describe($message);

        $this->assertSame(StatusEnum::FAILED, $activity->workflowStatus());
        $this->assertArrayNotHasKey('attachment_descriptions', $message->refresh()->getMessage());
        $this->assertStringContainsString("Look at this\n[Attachment]", $this->history($lead));

        $this->describer(self::WORKSHEET);
        $this->describe($message);

        $this->assertSame(
            [$file->getId() => 'Image "photo.png": ' . self::WORKSHEET],
            $message->refresh()->getMessage()['attachment_descriptions'],
        );
    }

    public function testEveryAppDescribesTheFilesOfItsMessages(): void
    {
        $rule = collect((array) config('workflows.app_default_rules'))
            ->firstWhere('activity', DescribeMessageFilesActivity::class);

        $this->assertSame(WorkflowEnum::ATTACH_FILE->value, $rule['trigger'] ?? null);
        $this->assertSame(Message::class, $rule['model'] ?? null);
    }

    public function testFilesAreDescribedByACheapModelUnlessTheAppNamesAnother(): void
    {
        $agent = $this->agent();
        $this->onGemini([ConfigurationEnum::GEMINI_MODEL->value => 'gemini-3.8-pro']);

        $this->assertSame(
            AgentProviderService::DEFAULT_ATTACHMENT_DESCRIPTION_GEMINI_MODEL,
            AgentProviderService::attachmentDescriptionProvider($agent)->getModel(),
        );

        $this->setAppSettings([AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_MODEL->value => 'gemini-3.8-flash']);

        $this->assertSame('gemini-3.8-flash', AgentProviderService::attachmentDescriptionProvider($agent)->getModel());
    }

    public function testAnAppOnBedrockOrOneThatNamesItDescribesFilesOnBedrock(): void
    {
        $agent = $this->agent();
        $this->onGemini([ConfigurationEnum::BEDROCK_KEY->value => 'test-key']);

        $this->setAppSettings([AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_PROVIDER->value => 'bedrock']);
        $named = AgentProviderService::attachmentDescriptionProvider($agent);

        $this->assertInstanceOf(KanvasBedrock::class, $named);
        $this->assertSame(BedrockClientService::defaultModel(), $named->getModel());

        $this->kanvasApp->del(AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_PROVIDER->value);
        $this->setAppSettings([
            ConfigurationEnum::AI_PROVIDER->value => 'bedrock',
            AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_MODEL->value => 'global.amazon.nova-2-lite-v1:0',
        ]);
        $own = AgentProviderService::attachmentDescriptionProvider($agent);

        $this->assertInstanceOf(KanvasBedrock::class, $own);
        $this->assertSame('global.amazon.nova-2-lite-v1:0', $own->getModel());
    }

    public function testTheAppsThinkingSettingIsNotSentToAModelThatDoesNotThink(): void
    {
        $agent = $this->agent();
        $this->onGemini([AgentRunConfigurationEnum::GEMINI_THINKING->value => 'low']);

        $parameters = function () use ($agent): array {
            $provider = AgentProviderService::attachmentDescriptionProvider($agent);

            return new ReflectionProperty($provider, 'parameters')->getValue($provider);
        };

        $this->assertArrayNotHasKey('generationConfig', $parameters());

        $this->setAppSettings([AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_MODEL->value => 'gemini-3.8-flash']);

        $this->assertSame('low', $parameters()['generationConfig']['thinkingConfig']['thinkingLevel']);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function onGemini(array $settings): void
    {
        $unset = [
            AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_MODEL->value,
            AgentRunConfigurationEnum::ATTACHMENT_DESCRIPTION_PROVIDER->value,
        ];
        $this->rememberAppSettings(...$unset);
        array_map($this->kanvasApp->del(...), $unset);

        $this->setAppSettings([
            ConfigurationEnum::AI_PROVIDER->value => 'gemini',
            ConfigurationEnum::GEMINI_KEY->value => 'test-key',
            ...$settings,
        ]);
    }

    /**
     * @return array{0: KanvasActivity, 1: array<string, mixed>}
     */
    private function describe(Message $message): array
    {
        $activity = new DescribeMessageFilesActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );

        return [$activity, $activity->execute($message, $this->kanvasApp, [])];
    }

    private function assertSkipped(KanvasActivity $activity, array $result): void
    {
        $this->assertTrue($result['skipped'] ?? false, 'expected a skip, got ' . json_encode($result));
        $this->assertSame(StatusEnum::SKIPPED, $activity->workflowStatus());
    }

    private function describer(string $answer): FakeNeuronProvider
    {
        $provider = new class ($answer) extends FakeNeuronProvider {
            public int $calls = 0;

            public function chat(Turn ...$messages): ProviderResponse
            {
                $this->calls++;

                return parent::chat(...$messages);
            }
        };

        $this->app->instance(AttachmentDescriptionService::DESCRIPTION_PROVIDER_BINDING, $provider);

        return $provider;
    }

    private function agent(): Agent
    {
        return Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create();
    }

    private function history(Lead $lead): string
    {
        $turns = new EntityRollupMessageStore(
            app: $lead->app,
            company: $lead->company,
            user: auth()->user(),
            entity: $lead,
        )->loadActive('thread');

        return implode("\n", array_map(static fn (Turn $turn): string => (string) $turn->getContent(), $turns));
    }
}
