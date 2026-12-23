<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\SalesAssist;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Activities\BaseAddLeadCommentFromAgentMessageActivity;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Override;
use Tests\Connectors\Traits\RegistersInternalIntegration;
use Tests\TestCase;

/**
 * A note a rep types on a person names no lead, and a dealer CRM files notes on leads only.
 */
final class AddLeadCommentPeopleNoteTest extends TestCase
{
    use DatabaseTransactions;
    use RegistersInternalIntegration;

    protected $connectionsToTransact = [null, 'social', 'crm', 'ecosystem', 'workflow'];

    /** @var list<array{lead: int, note: string}> */
    public array $pushed = [];

    public bool $activeLeadOnly = false;

    public function testPersonNoteGoesToTheirActiveLead(): void
    {
        $people = $this->createPerson();
        $active = $this->createLead($people, 'Active');
        $this->createLead($people, 'Lost');

        $result = $this->push($this->repNote($people, 'Wants the blue one'));

        $this->assertSame($active->getId(), $result['lead'] ?? null);
        $this->assertSame([$active->getId()], array_column($this->pushed, 'lead'));
    }

    public function testPersonNoteFallsBackToTheirLastLeadWhenNoneIsActive(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Lost');
        $last = $this->createLead($people, 'Sold');

        $result = $this->push($this->repNote($people, 'Called back after the sale'));

        $this->assertSame($last->getId(), $result['lead'] ?? null);
    }

    public function testConnectorThatNeedsAnActiveLeadDoesNotFallBackToAClosedOne(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Sold');
        $this->activeLeadOnly = true;

        $result = $this->push($this->repNote($people, 'Called back after the sale'));

        $this->assertSame('Message is not linked to a Lead entity', $result['error'] ?? null);
        $this->assertSame([], $this->pushed);
    }

    public function testConnectorThatNeedsAnActiveLeadStillUsesTheActiveOne(): void
    {
        $people = $this->createPerson();
        $active = $this->createLead($people, 'Active');
        $this->createLead($people, 'Sold');
        $this->activeLeadOnly = true;

        $result = $this->push($this->repNote($people, 'Wants the blue one'));

        $this->assertSame($active->getId(), $result['lead'] ?? null);
    }

    public function testPersonNoteFailsCleanlyWhenThePersonHasNoLead(): void
    {
        $result = $this->push($this->repNote($this->createPerson(), 'No lead yet'));

        $this->assertSame('Message is not linked to a Lead entity', $result['error'] ?? null);
        $this->assertSame([], $this->pushed);
    }

    public function testMessageLinkedToALeadKeepsThatLead(): void
    {
        $people = $this->createPerson();
        $linked = $this->createLead($people, 'Lost');
        $this->createLead($people, 'Active');

        $note = $this->repNote($people, 'About the old deal');
        $note->addEntity($linked);

        $result = $this->push($note);

        $this->assertSame($linked->getId(), $result['lead'] ?? null);
    }

    /**
     * Production bodies carry `from_me` from the frontend, and a rep's note read as the customer
     * speaking when it was false.
     */
    public function testPersonNoteIsSignedByTheRepAndNeverReadsAsTheCustomer(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');
        $user = auth()->user();

        $this->push($this->repNote($people, 'Prefers a call after 5pm', fromMe: false));

        $this->assertSame(
            '(Notes) ' . trim($user->firstname . ' ' . $user->lastname) . ': Prefers a call after 5pm',
            $this->pushed[0]['note'] ?? null
        );
    }

    /**
     * `message_verb` is optional on `addMessageToPeopleChannel` and defaults to `comment`.
     */
    public function testPersonNoteWithTheDefaultVerbNeverReadsAsTheCustomer(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');
        $user = auth()->user();

        $this->push($this->repNote($people, 'Prefers a call after 5pm', fromMe: false, verb: 'comment'));

        $this->assertSame(
            '(Notes) ' . trim($user->firstname . ' ' . $user->lastname) . ': Prefers a call after 5pm',
            $this->pushed[0]['note'] ?? null
        );
    }

    public function testAgentAnswerOnThePersonsNotesChannelIsNotPushed(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');

        $result = $this->push(
            $this->repNote($people, 'Here is what I found', verb: 'ai-agent-response', fromIa: true)
        );

        $this->assertSame('Message is not linked to a Lead entity', $result['error'] ?? null);
        $this->assertSame([], $this->pushed);
    }

    public function testPersonNoteIsPushedOnce(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');
        $note = $this->repNote($people, 'Only once');

        $this->push($note);
        $second = $this->push($note);

        $this->assertSame('Message has already been sent to CRM', $second['error'] ?? null);
        $this->assertCount(1, $this->pushed);
    }

    public function testPrivatePersonNoteIsStillRefused(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');

        $result = $this->push($this->repNote($people, 'Internal only', isPublic: false));

        $this->assertSame('Message is locked or not public, cannot add comment', $result['error'] ?? null);
        $this->assertSame([], $this->pushed);
    }

    public function testLockedPersonNoteIsStillRefused(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');

        $result = $this->push($this->repNote($people, 'Locked', isLocked: true));

        $this->assertSame('Message is locked or not public, cannot add comment', $result['error'] ?? null);
        $this->assertSame([], $this->pushed);
    }

    /**
     * What the backend files about a person (AI changes, opt-outs) is linked to the person too, on
     * their default channel. It never reached a CRM and a lead on the person must not change that.
     */
    public function testBackendNoteOnThePersonsDefaultChannelIsNotPushed(): void
    {
        $people = $this->createPerson();
        $this->createLead($people, 'Active');

        $note = new RecordPeopleNoteAction($people)->execute(
            body: 'Sally Mode set to idle',
            actingUser: auth()->user(),
            fromIa: false,
            isPublic: true,
            messageTypeVerb: LeadMessageTypeEnum::NOTES->value,
            runWorkflow: false,
        );

        $this->assertInstanceOf(People::class, $note->entity(People::class));

        $result = $this->push($note->fresh());

        $this->assertSame('Message is not linked to a Lead entity', $result['error'] ?? null);
        $this->assertSame([], $this->pushed);
    }

    private function push(Message $message): array
    {
        $this->registerInternalIntegration();

        return $this->activity()->execute($message, app(Apps::class), []);
    }

    /**
     * Filed the way `addMessageToPeopleChannel` files it: on the person's Notes channel, with the
     * body the frontend sends.
     */
    private function repNote(
        People $people,
        string $content,
        bool $fromMe = true,
        bool $isPublic = true,
        bool $isLocked = false,
        string $verb = LeadMessageTypeEnum::NOTES->value,
        bool $fromIa = false
    ): Message {
        $app = app(Apps::class);
        $user = auth()->user();

        $message = Message::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withMessageType(MessageTypeService::getOrCreate($app, $verb))
            ->create([
                'message' => [
                    'content' => $content,
                    'raw' => $content,
                    'from_human' => ! $fromIa,
                    'from_me' => $fromMe,
                    'from_ia' => $fromIa,
                    'message_id' => uniqid('note-'),
                    'chat_jid' => null,
                    'client_ref' => uniqid('ref-'),
                ],
                'is_public' => (int) $isPublic,
                'is_locked' => (int) $isLocked,
            ]);

        $people->notes->addMessage($message, $user);

        return $message->fresh();
    }

    private function createPerson(): People
    {
        $user = auth()->user();

        return People::factory()
            ->withUserId($user->getId())
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create();
    }

    private function createLead(People $people, string $statusName): Lead
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        $statusId = DB::connection('crm')->table('leads_status')->insertGetId([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'name' => $statusName,
            'is_default' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create(['leads_status_id' => $statusId]);
    }

    private function activity(): BaseAddLeadCommentFromAgentMessageActivity
    {
        return new class ($this) extends BaseAddLeadCommentFromAgentMessageActivity {
            public function __construct(
                private readonly AddLeadCommentPeopleNoteTest $test,
            ) {
            }

            public function workflowId()
            {
                return null;
            }

            #[Override]
            protected function getIntegration(): IntegrationsEnum
            {
                return IntegrationsEnum::INTERNAL;
            }

            #[Override]
            protected function validateCompanyIntegration(Message $message): ?array
            {
                return null;
            }

            #[Override]
            protected function personNoteNeedsActiveLead(): bool
            {
                return $this->test->activeLeadOnly;
            }

            #[Override]
            protected function addNoteToExternalSystem(
                Lead $lead,
                string $note,
                Message $message,
                Apps $app
            ): mixed {
                $this->test->pushed[] = ['lead' => $lead->getId(), 'note' => $note];

                return $note;
            }
        };
    }
}
