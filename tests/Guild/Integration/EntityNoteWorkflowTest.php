<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Tests\Stubs\Workflow\MessageChannelsRecordingActivity;
use Tests\TestCase;
use Tests\Workflow\Support\BuildsSyncRules;
use Tests\Workflow\Support\PlainRecordingActivity;

/**
 * A note typed on a person or an organization announces itself to the Message rules after it is on
 * its Notes channel, because the rules that copy it into a CRM find its person through that channel.
 */
final class EntityNoteWorkflowTest extends TestCase
{
    use BuildsSyncRules;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'social', 'workflow'];

    private const ADD_PEOPLE_NOTE = '
        mutation addMessageToPeopleChannel($input: PeopleMessageInput!) {
            addMessageToPeopleChannel(input: $input) { id }
        }
    ';

    private const ADD_ORGANIZATION_NOTE = '
        mutation addMessageToOrganizationChannel($input: OrganizationMessageInput!) {
            addMessageToOrganizationChannel(input: $input) { id }
        }
    ';

    protected function setUp(): void
    {
        parent::setUp();

        MessageChannelsRecordingActivity::reset();
    }

    public function testPersonNoteFiresCreatedOnceAndIsAlreadyOnTheNotesChannel(): void
    {
        $this->recordCreatedMessages();
        $people = $this->seedPeople();

        $messageId = (int) $this->graphQL(self::ADD_PEOPLE_NOTE, [
            'input' => [
                'people_id' => (string) $people->getId(),
                'message_verb' => 'notes',
                'message' => ['content' => 'Wants the blue one', 'from_me' => true],
            ],
        ])->assertSuccessful()->assertGraphQLErrorFree()->json('data.addMessageToPeopleChannel.id');

        $this->assertSame([['people-notes-' . $people->getId()]], $this->channelsSeenFor($messageId));
    }

    public function testOrganizationNoteFiresCreatedOnceAndIsAlreadyOnTheNotesChannel(): void
    {
        $this->recordCreatedMessages();
        $user = auth()->user();

        $organization = Organization::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'users_id' => $user->getId(),
            'name' => 'Note Workflow Corp ' . uniqid(),
            'address' => '',
            'total_employees' => 0,
        ]);

        $messageId = (int) $this->graphQL(self::ADD_ORGANIZATION_NOTE, [
            'input' => [
                'organization_id' => (string) $organization->getId(),
                'message' => ['content' => 'Contract sent for signature'],
            ],
        ])->assertSuccessful()->assertGraphQLErrorFree()->json('data.addMessageToOrganizationChannel.id');

        $this->assertSame([['organization-notes-' . $organization->getId()]], $this->channelsSeenFor($messageId));
    }

    /**
     * The note is saved before the rules hear of it, so an error from them must not reach the client:
     * it would post the note again.
     */
    public function testPersonNoteIsReturnedAndKeptOnceWhenTheDispatchThrows(): void
    {
        $this->createSyncRule(
            app: app(Apps::class),
            event: WorkflowEnum::CREATED->value,
            modelClass: Message::class,
            activityClass: PlainRecordingActivity::class,
            company: auth()->user()->getCurrentCompany(),
            params: ['boom' => true],
        );
        $people = $this->seedPeople();

        $messageId = (int) $this->graphQL(self::ADD_PEOPLE_NOTE, [
            'input' => [
                'people_id' => (string) $people->getId(),
                'message_verb' => 'notes',
                'message' => ['content' => 'Kept through a failed rule'],
            ],
        ])->assertSuccessful()->assertGraphQLErrorFree()->json('data.addMessageToPeopleChannel.id');

        $this->assertGreaterThan(0, $messageId);
        $this->assertSame([$messageId], $people->notes->messages()->pluck('messages.id')->all());
    }

    private function recordCreatedMessages(): void
    {
        $this->createSyncRule(
            app: app(Apps::class),
            event: WorkflowEnum::CREATED->value,
            modelClass: Message::class,
            activityClass: MessageChannelsRecordingActivity::class,
            company: auth()->user()->getCurrentCompany(),
        );
    }

    /**
     * One entry per time the rule ran for the message.
     *
     * @return list<list<string>>
     */
    private function channelsSeenFor(int $messageId): array
    {
        return array_column(
            array_filter(
                MessageChannelsRecordingActivity::$calls,
                fn (array $call): bool => $call['entity_id'] === $messageId
            ),
            'channels'
        );
    }

    private function seedPeople(): People
    {
        $user = auth()->user();

        /** @var People $people */
        $people = PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();

        return $people;
    }
}
