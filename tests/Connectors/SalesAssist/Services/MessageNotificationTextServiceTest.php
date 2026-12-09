<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\Services;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Pipelines\Models\Pipeline;
use Kanvas\ActionEngine\Pipelines\Models\PipelineStage;
use Kanvas\ActionEngine\Pipelines\Models\PipelineStageMessage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Services\MessageNotificationTextService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use Tests\TestCase;

/**
 * Not every pipeline stage has a message template, and the CRM note push (VinSolutions, Elead,
 * DriveCentric) asks for one on every engagement: a stage without it gives empty text, not an error.
 */
final class MessageNotificationTextServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'crm', 'social', 'action_engine'];

    public function testAStageWithNoTemplateGivesNoText(): void
    {
        $service = new MessageNotificationTextService($this->engagement());

        $this->assertSame('', $service->cardText());
        $this->assertSame('', $service->notificationText());
    }

    public function testAStageTemplateIsRenderedForTheContact(): void
    {
        $engagement = $this->engagement();

        PipelineStageMessage::create([
            'pipelines_stages_id' => $engagement->pipelines_stages_id,
            'message' => "contact ~ ' sent the ' ~ postTitle",
            'message_notification' => "contact ~ ' read the ' ~ postTitle",
        ]);

        $service = new MessageNotificationTextService($engagement);
        $contact = trim((string) $engagement->lead->people->name);

        $this->assertSame($contact . ' sent the Trade walk', $service->cardText());
        $this->assertSame($contact . ' read the Trade walk', $service->notificationText());
    }

    private function engagement(): Engagement
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $message = Message::factory()->create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'message' => [
                'text' => 'Trade walk',
                'verb' => 'trade-walk',
                'status' => 'submitted',
            ],
        ]);

        AppModuleMessage::create([
            'message_id' => $message->getId(),
            'message_types_id' => $message->message_types_id,
            'apps_id' => $message->apps_id,
            'companies_id' => $message->companies_id,
            'system_modules' => Lead::class,
            'entity_id' => $lead->getId(),
            'is_deleted' => 0,
        ]);

        $pipeline = Pipeline::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'name' => 'Trade walk',
            'slug' => 'trade-walk-' . Str::random(8),
            'weight' => 0,
        ]);

        $stage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Submitted',
            'slug' => 'submitted',
            'weight' => 1,
        ]);

        // The observer's notification fan-out needs a company action; the text does not. With events
        // off the uuid hook is off too.
        return Engagement::withoutEvents(fn (): Engagement => Engagement::create([
            'uuid' => (string) Str::uuid(),
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'users_id' => $user->getId(),
            'companies_actions_id' => 0,
            'message_id' => $message->getId(),
            'leads_id' => $lead->getId(),
            'people_id' => $lead->people_id,
            'pipelines_stages_id' => $stage->getId(),
            'entity_uuid' => (string) Str::uuid(),
            'slug' => 'engagement-' . Str::random(8),
        ]));
    }
}
