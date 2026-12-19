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
use Kanvas\Connectors\SalesAssist\Services\MessageNoteService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\AppModuleMessage;
use Kanvas\Social\Messages\Models\Message;
use Tests\TestCase;
use Tests\Traits\BuildsSalesAppFixtures;
use Throwable;

/**
 * The one note Elead, VinSolutions, DriveCentric and Reynolds push for an engagement message. A blank
 * one reached Elead as a single space and was refused ("Comment is required", KANVAS-ECOSYSTEM-6X4).
 */
final class MessageNoteServiceCrmNoteTest extends TestCase
{
    use BuildsSalesAppFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'crm', 'social', 'action_engine'];

    private Lead $lead;
    private string $verb;
    private PipelineStage $stage;

    protected function setUp(): void
    {
        parent::setUp();

        $user = auth()->user();
        $this->lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create();

        // The engagement lookup goes verb → action → the company's action → its pipeline → the stage.
        $action = $this->makeSalesAppAction('Trade walk');
        $companyAction = $this->makeSalesApp($action, $this->lead->company, isActive: true);
        $this->verb = $action->slug;

        $pipeline = Pipeline::create([
            'apps_id' => $this->lead->apps_id,
            'companies_id' => $this->lead->companies_id,
            'users_id' => $this->lead->users_id,
            'name' => 'Trade walk',
            'slug' => 'trade-walk-' . Str::random(8),
            'weight' => 0,
        ]);
        $companyAction->update(['pipelines_id' => $pipeline->getId()]);

        $this->stage = PipelineStage::create([
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Submitted',
            'slug' => 'submitted',
            'weight' => 1,
        ]);
    }

    public function testAMessageWithNoEngagementHasNoNote(): void
    {
        $this->assertNull(new MessageNoteService($this->message())->crmNote($this->lead));
    }

    public function testAStageWithNoTemplateAndNoLinkHasNoNote(): void
    {
        $message = $this->message();
        $this->engagementFor($message);

        $this->assertNull(new MessageNoteService($message)->crmNote($this->lead));
    }

    public function testTheNoteIsTheCardTextAndTheLink(): void
    {
        $message = $this->message(['link' => 'https://example.com/trade-walk']);
        $this->engagementFor($message, template: "'Trade walk submitted'");

        $this->assertSame(
            'Trade walk submitted https://example.com/trade-walk',
            new MessageNoteService($message)->crmNote($this->lead)
        );
    }

    public function testAReplyCanTakeTheEngagementOfItsParent(): void
    {
        $parent = $this->message();
        $this->engagementFor($parent, template: "'Trade walk submitted'");
        $reply = $this->message(['parent_id' => $parent->getId()]);

        $this->assertNull(new MessageNoteService($reply)->crmNote($this->lead));
        $this->assertSame(
            'Trade walk submitted',
            new MessageNoteService($reply)->crmNote($this->lead, engagementFromParent: true)
        );
    }

    public function testACardThatFailsToRenderFailsThePush(): void
    {
        // Not linked to the lead, so the card has no contact to render.
        $message = $this->message(linkedToLead: false);
        $this->engagementFor($message, template: "'Trade walk submitted'");

        $this->expectException(Throwable::class);

        new MessageNoteService($message)->crmNote($this->lead);
    }

    private function message(array $attributes = [], bool $linkedToLead = true): Message
    {
        $link = $attributes['link'] ?? null;
        unset($attributes['link']);

        $message = Message::factory()->create([
            'apps_id' => $this->lead->apps_id,
            'companies_id' => $this->lead->companies_id,
            'message' => array_filter([
                'text' => 'Trade walk',
                'verb' => $this->verb,
                'status' => 'submitted',
                'link' => $link,
            ]),
            ...$attributes,
        ]);

        if (! $linkedToLead) {
            return $message;
        }

        AppModuleMessage::create([
            'message_id' => $message->getId(),
            'message_types_id' => $message->message_types_id,
            'apps_id' => $message->apps_id,
            'companies_id' => $message->companies_id,
            'system_modules' => Lead::class,
            'entity_id' => $this->lead->getId(),
            'is_deleted' => 0,
        ]);

        return $message;
    }

    private function engagementFor(Message $message, ?string $template = null): Engagement
    {
        if ($template !== null) {
            PipelineStageMessage::create([
                'pipelines_stages_id' => $this->stage->getId(),
                'message' => $template,
                'message_notification' => $template,
            ]);
        }

        // As in MessageNotificationTextServiceTest: the observer's fan-out needs a company action the
        // note does not.
        return Engagement::withoutEvents(fn (): Engagement => Engagement::create([
            'uuid' => (string) Str::uuid(),
            'apps_id' => $this->lead->apps_id,
            'companies_id' => $this->lead->companies_id,
            'users_id' => $this->lead->users_id,
            'companies_actions_id' => 0,
            'message_id' => $message->getId(),
            'leads_id' => $this->lead->getId(),
            'people_id' => $this->lead->people_id,
            'pipelines_stages_id' => $this->stage->getId(),
            'entity_uuid' => (string) Str::uuid(),
            'slug' => 'engagement-' . Str::random(8),
        ]));
    }
}
