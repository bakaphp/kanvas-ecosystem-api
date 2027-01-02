<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssist;

use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Activities\BaseAddLeadCommentFromAgentMessageActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Regions\Models\Regions;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Models\Integrations;
use Tests\TestCase;

final class AddLeadCommentExternalFailureTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['social', 'crm', 'ecosystem', 'workflow'];

    /**
     * A throw from the external CRM (e.g. a 401 when a tenant's credentials expire)
     * must be swallowed into a failWorkflow inside the closure, never propagate to
     * executeIntegration's catch — which would report() it to Sentry. We assert the
     * returned array is the failWorkflow shape (has 'lead', no 'trace'): the
     * executeIntegration catch path would instead add 'company'/'trace'.
     */
    public function testExternalSystemThrowBecomesFailWorkflowWithoutPropagating(): void
    {
        [$message, $lead] = $this->messageLinkedToLead(
            'note',
            ['content' => 'Sally AI: Hola, interested in a car', 'from_me' => false]
        );

        $result = $this->activity(new Exception('HTTP Error: 401'))->execute($message, app(Apps::class), []);

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString('401', $result['error']);
        // failWorkflow shape — proves the throw was caught in the closure, not by
        // executeIntegration (which would report() to Sentry and add a 'trace' key).
        $this->assertArrayHasKey('lead', $result);
        $this->assertEquals($lead->getId(), $result['lead']);
        $this->assertArrayNotHasKey('trace', $result);
    }

    public function testAPlainTextNoteReachesTheCrm(): void
    {
        [$message, $lead] = $this->messageLinkedToLead('notes', 'Wants the blue one');

        $result = $this->activity()->execute($message, app(Apps::class), []);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertStringEndsWith(': Wants the blue one', $result['note']);
        $this->assertEquals($lead->getId(), $result['lead']);
    }

    public function testTheSignatureTokenIsNotFiledOnTheCrmNote(): void
    {
        [$message] = $this->messageLinkedToLead('notes', "Thanks for writing.\n\n[SIGNATURE]\n\nSee you soon.");

        $result = $this->activity()->execute($message, app(Apps::class), []);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertStringNotContainsString('[SIGNATURE]', $result['note']);
        $this->assertStringEndsWith(': Thanks for writing.' . "\n\nSee you soon.", $result['note']);
    }

    public function testATokenOnlyMessageIsSkippedLikeAnEmptyOne(): void
    {
        [$message] = $this->messageLinkedToLead('notes', '[SIGNATURE]');

        $result = $this->activity()->execute($message, app(Apps::class), []);

        $this->assertSame('Message content is empty', $result['error']);
        $this->assertArrayNotHasKey('note', $result);
    }

    public function testAMessageWithNoTextIsSkippedInsteadOfFilingItsJson(): void
    {
        [$message] = $this->messageLinkedToLead(
            'twilio-sms',
            ['content' => '', 'from_me' => false, 'files' => ['photo.jpg']]
        );

        $result = $this->activity()->execute($message, app(Apps::class), []);

        $this->assertSame('Message content is empty', $result['error']);
        $this->assertArrayNotHasKey('note', $result);
    }

    /**
     * @return array{0: Message, 1: Lead}
     */
    private function messageLinkedToLead(string $verb, array|string $body): array
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $lead = Lead::factory()
            ->withAppAndCompany($app->getId(), $company->getId())
            ->create();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );

        $messageType = MessageType::firstOrCreate(
            ['apps_id' => $app->getId(), 'languages_id' => 1, 'verb' => $verb],
            ['name' => ucfirst($verb)]
        );

        $channel = Channel::firstOrCreate(
            [
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'slug' => 'external-failure-test-channel',
            ],
            ['name' => 'Test channel', 'description' => 'Test channel', 'users_id' => auth()->user()->getId()]
        );

        $message = Message::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withMessageType($messageType)
            ->create([
                'message' => $body,
                'is_public' => 1,
                'is_locked' => 0,
            ]);

        DB::connection('social')->table('app_module_message')->insert([
            'message_id' => $message->getId(),
            'message_types_id' => $messageType->getId(),
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'system_modules' => Lead::class,
            'entity_id' => $lead->getId(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $message = $message->fresh();
        $channel->addMessage($message);

        $region = Regions::getDefault($company, $app);
        if (! $region) {
            $region = Regions::create([
                'apps_id' => $app->getId(),
                'companies_id' => $company->getId(),
                'users_id' => 0,
                'name' => 'Region ' . uniqid(),
                'is_default' => 1,
                'is_deleted' => 0,
            ]);
        }

        $this->registerInternalIntegration($company->getId(), $region);

        return [$message, $lead];
    }

    private function registerInternalIntegration(int $companiesId, Regions $region): IntegrationsCompany
    {
        return IntegrationsCompany::firstOrCreate(
            [
                'companies_id' => $companiesId,
                'integrations_id' => Integrations::getByName(IntegrationsEnum::INTERNAL->value)->getId(),
                'region_id' => $region->getId(),
            ],
            [
                'status_id' => Status::where('slug', StatusEnum::ACTIVE->value)->where('apps_id', 0)->firstOrFail()->getId(),
                'is_active' => 1,
            ]
        );
    }

    private function activity(?Exception $crmFailure = null): BaseAddLeadCommentFromAgentMessageActivity
    {
        return new class ($crmFailure) extends BaseAddLeadCommentFromAgentMessageActivity {
            public function __construct(private readonly ?Exception $crmFailure)
            {
            }

            public function workflowId()
            {
                return null;
            }

            protected function getIntegration(): IntegrationsEnum
            {
                return IntegrationsEnum::INTERNAL;
            }

            protected function validateCompanyIntegration(Message $message): ?array
            {
                return null;
            }

            protected function addNoteToExternalSystem(Lead $lead, string $note, Message $message, Apps $app): mixed
            {
                return $this->crmFailure === null ? $note : throw $this->crmFailure;
            }
        };
    }
}
