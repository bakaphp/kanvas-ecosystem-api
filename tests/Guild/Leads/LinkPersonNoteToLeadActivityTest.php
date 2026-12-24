<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Activities\LinkPersonNoteToLeadActivity;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Kanvas\Workflow\Rules\Models\Action;
use Kanvas\Workflow\Rules\Models\RuleAction;
use Kanvas\Workflow\Rules\Models\RuleWorkflowAction;
use Tests\Guild\Concerns\SeedsPeopleWithLeads;
use Tests\Stubs\Workflow\RecordingLinkedLeadActivity;
use Tests\TestCase;
use Tests\Workflow\Support\BuildsSyncRules;

final class LinkPersonNoteToLeadActivityTest extends TestCase
{
    use BuildsSyncRules;
    use DatabaseTransactions;
    use SeedsPeopleWithLeads;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'social', 'workflow'];

    public function testANoteOnAPersonIsLinkedToTheirActiveLead(): void
    {
        $people = $this->seedPeople();
        $lead = $this->seedLead($people, 'Active');
        $this->seedLead($people, 'Sold');
        $note = $this->sendFromSalesAssist($people);

        $this->assertNull($note->entity(Lead::class));

        $result = $this->runActivity($note);

        $this->assertSame($lead->getId(), $result['lead_id']);

        $note = Message::getById($note->getId(), app(Apps::class));
        $this->assertSame($lead->getId(), $note->entity(Lead::class)?->getId());
        $this->assertSame($people->getId(), $note->entity(People::class)?->getId());

        $this->assertTrue($this->runActivity($note)['skipped']);
        $this->assertSame(2, $note->appModuleMessages()->count());
    }

    public function testAsTheFirstStepOfARuleTheNextStepFindsTheLead(): void
    {
        $people = $this->seedPeople();
        $lead = $this->seedLead($people, 'Active');
        RecordingLinkedLeadActivity::reset();

        $rule = $this->createSyncRule(
            app: app(Apps::class),
            event: WorkflowEnum::CREATED->value,
            modelClass: Message::class,
            activityClass: RecordingLinkedLeadActivity::class,
            company: auth()->user()->getCurrentCompany(),
        );
        $rule->workflowActivities()->update(['weight' => 2]);

        // Added after the push, so only its weight can put it first.
        RuleAction::factory()->create([
            'rules_id' => $rule->getId(),
            'rules_workflow_actions_id' => RuleWorkflowAction::factory()->create([
                'actions_id' => Action::factory()->create([
                    'name' => 'Link Person Note To Lead',
                    'model_name' => LinkPersonNoteToLeadActivity::class,
                ])->getId(),
                'system_modules_id' => $rule->systems_modules_id,
            ])->getId(),
            'weight' => 1,
        ]);

        $this->sendFromSalesAssist($people);

        $this->assertSame([['lead_id' => $lead->getId()]], array_column(RecordingLinkedLeadActivity::$calls, 'params'));
    }

    public function testALeadWhoseOpenStatusIsNotNamedActiveIsLinked(): void
    {
        $people = $this->seedPeople();
        $lead = $this->seedLead($people, 'Open');

        $this->assertSame(
            $lead->getId(),
            $this->runActivity($this->sendFromSalesAssist($people))['lead_id']
        );
    }

    public function testAClosedLeadIsNotLinked(): void
    {
        $people = $this->seedPeople();
        $this->seedLead($people, 'Sold');

        $this->assertSkippedWithoutLead($this->sendFromSalesAssist($people));
    }

    public function testAMessageThatIsNotANoteIsNotLinked(): void
    {
        $people = $this->seedPeople();
        $this->seedLead($people, 'Active');

        $this->assertSkippedWithoutLead($this->sendFromSalesAssist($people, 'twilio-sms'));
    }

    public function testAPersonOfAnotherCompanyIsNotLinked(): void
    {
        $people = $this->seedPeople(Companies::factory()->create()->getId());
        $this->seedLead($people, 'Active');

        $this->assertSkippedWithoutLead($this->sendFromSalesAssist($people));
    }

    public function testAPersonOfAnotherAppIsNotLinked(): void
    {
        $people = $this->seedPeople();
        $lead = $this->seedLead($people, 'Active');
        $note = $this->sendFromSalesAssist($people);
        $people->updateQuietly(['apps_id' => $people->apps_id + 1]);
        $lead->updateQuietly(['apps_id' => $people->apps_id]);

        $this->assertSkippedWithoutLead(Message::getById($note->getId(), app(Apps::class)));
    }

    private function assertSkippedWithoutLead(Message $message): void
    {
        $this->assertTrue($this->runActivity($message)['skipped']);
        $this->assertNull(Message::getById($message->getId(), app(Apps::class))->entity(Lead::class));
    }

    private function runActivity(Message $message): array
    {
        return new LinkPersonNoteToLeadActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        )->execute($message, app(Apps::class), []);
    }

    /**
     * The generic mutation with the person as the entity: what the app sends for a note on a person.
     */
    private function sendFromSalesAssist(People $people, string $verb = LeadMessageTypeEnum::NOTES->value): Message
    {
        $app = app(Apps::class);

        $id = $this->graphQL(
            'mutation createMessage($input: MessageInput!) { createMessage(input: $input) { id } }',
            [
                'input' => [
                    'message_verb' => $verb,
                    'message' => ['content' => 'Wants the blue one', 'from_human' => true, 'from_me' => true],
                    'system_modules_id' => (string) SystemModulesRepository::getByModelName(People::class, $app)->getId(),
                    'entity_id' => (string) $people->getId(),
                    'channel_slug' => 'people-notes-' . $people->getId(),
                ],
            ]
        )->assertSuccessful()->assertGraphQLErrorFree()->json('data.createMessage.id');

        return Message::getById((int) $id, $app);
    }
}
