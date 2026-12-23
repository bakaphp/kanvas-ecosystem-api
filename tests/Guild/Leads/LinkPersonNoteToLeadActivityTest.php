<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Activities\LinkPersonNoteToLeadActivity;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Kanvas\Workflow\Rules\Actions\WireRuleAction;
use Kanvas\Workflow\Rules\Enums\ActionKindEnum;
use Kanvas\Workflow\Rules\Models\Action;
use Kanvas\Workflow\Rules\Models\RuleAction;
use Tests\Guild\Leads\Fixtures\RecordsLinkedLeadActivity;
use Tests\TestCase;

final class LinkPersonNoteToLeadActivityTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'social', 'workflow'];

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
        RecordsLinkedLeadActivity::$leadIds = [];

        // Wired last and weighted first, so only the weight can put the link before the push.
        $this->wireStep(RecordsLinkedLeadActivity::class, 2);
        $this->wireStep(LinkPersonNoteToLeadActivity::class, 1);

        $this->sendFromSalesAssist($people);

        $this->assertSame([$lead->getId()], RecordsLinkedLeadActivity::$leadIds);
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

    private function wireStep(string $activityClass, int $weight): void
    {
        $action = Action::query()->firstOrCreate(
            ['model_name' => $activityClass],
            ['name' => class_basename($activityClass), 'kind' => ActionKindEnum::WORKFLOW->value]
        );

        $rule = new WireRuleAction(
            app: app(Apps::class),
            companyId: auth()->user()->getCurrentCompany()->getId(),
            entityClass: Message::class,
            ruleTypeName: WorkflowEnum::CREATED->value,
            activityClass: $activityClass,
            name: 'Person note to CRM test',
            description: 'test',
        )->execute();

        RuleAction::query()
            ->where('rules_id', $rule->getId())
            ->whereRelation('activity', 'actions_id', $action->getId())
            ->update(['weight' => $weight]);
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

    private function seedPeople(?int $companyId = null): People
    {
        $user = auth()->user();

        /** @var People $people */
        $people = PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($companyId ?? $user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();

        return $people;
    }

    private function seedLead(People $people, string $statusName): Lead
    {
        $status = LeadStatus::create([
            'apps_id' => $people->apps_id,
            'companies_id' => $people->companies_id,
            'name' => $statusName,
            'is_default' => 0,
        ]);

        return Lead::factory()
            ->withUserId($people->users_id)
            ->withAppId($people->apps_id)
            ->withCompanyId($people->companies_id)
            ->withPeopleId($people->getId())
            ->create(['leads_status_id' => $status->getId()]);
    }
}
