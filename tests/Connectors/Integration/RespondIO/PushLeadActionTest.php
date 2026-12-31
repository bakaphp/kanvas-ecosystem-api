<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\RespondIO;

use Baka\Support\Str;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\RespondIO\Actions\PushLeadAction;
use Kanvas\Connectors\RespondIO\Enums\ConfigurationEnum;
use Kanvas\Connectors\RespondIO\Enums\CustomFieldEnum;
use Kanvas\Connectors\RespondIO\Exceptions\ContactNotReadyException;
use Kanvas\Connectors\RespondIO\Jobs\CompleteLeadPushJob;
use Kanvas\Guild\Actions\CreateEntityNotesChannelAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\SmsOptOutNoticeService;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use ReflectionClass;
use Tests\TestCase;

final class PushLeadActionTest extends TestCase
{
    private const string QUEUED_MESSAGE = "Your request cannot be processed at the moment as it's in the queue. "
        . 'Please try again in a few minutes.';

    public function testPushesLeadAsContactToRespondIO(): void
    {
        $lead = $this->leadWithContacts();
        $people = $lead->people;

        $expectedPhone = Str::toE164($people->getAllPhones()->first()->value);
        $expectedIdentifier = 'phone:' . $expectedPhone;
        $expectedContactId = 'contact_abc123';

        $this->fakeRespondIO([
            'api.respond.io/v2/contact/create_or_update/*' => Http::response(
                ['id' => $expectedContactId, 'phone' => $expectedPhone],
                200
            ),
        ]);

        $response = new PushLeadAction($lead)->execute();

        $this->assertSame($expectedContactId, $response['id']);
        $this->assertSame($expectedContactId, $people->fresh()->get(CustomFieldEnum::RESPONDIO_CONTACT_ID->value));

        Http::assertSent(function (Request $request) use ($expectedIdentifier, $expectedPhone) {
            if (! str_contains($request->url(), 'create_or_update/' . $expectedIdentifier)) {
                return false;
            }

            $body = $request->data();

            return ($body['phone'] ?? null) === $expectedPhone
                && array_key_exists('firstName', $body)
                && array_key_exists('lastName', $body)
                && array_key_exists('email', $body);
        });
    }

    public function testThrowsWhenLeadHasNoPhoneOrEmail(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        // Company setting takes precedence over the app one, which other tests in the suite
        // also write — paratest runs them concurrently against the same app row.
        $company->set(ConfigurationEnum::BEARER_TOKEN->value, 'test-bearer-token');

        // People created without ->withContacts() has no phones/emails
        $people = People::factory()
            ->withAppId($app->getId())
            ->withUserId($user->getId())
            ->withCompanyId($company->getId())
            ->create();

        $lead = Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create();

        Http::fake();

        $this->expectExceptionMessage('Lead people record has no phone or email');

        new PushLeadAction($lead)->execute();

        Http::assertNothingSent();
    }

    /**
     * A contact Respond.io has only just accepted answers 449 to anything else for a while: the
     * push is not a failure, the rest of it runs later.
     */
    public function testARecentlyCreatedContactDefersTheRestOfThePush(): void
    {
        Queue::fake([CompleteLeadPushJob::class]);
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/*/conversation/status' => $this->stillBeingCreated()]);

        $response = new PushLeadAction($lead)->execute();

        $this->assertSame('deferred', $response['follow_up']);
        Queue::assertPushed(
            CompleteLeadPushJob::class,
            fn (CompleteLeadPushJob $job): bool => $job->lead->is($lead) && $job->delay !== null
        );
    }

    /**
     * A second push seconds after the first finds the contact itself still in Respond.io's queue.
     */
    public function testAContactStillQueuedFromAnEarlierPushDefersThePush(): void
    {
        Queue::fake([CompleteLeadPushJob::class]);
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/create_or_update/*' => $this->stillBeingCreated()]);

        $response = new PushLeadAction($lead)->execute();

        $this->assertSame('deferred', $response['follow_up']);
        Queue::assertPushed(CompleteLeadPushJob::class);
    }

    /**
     * Two retries running side by side would both find no note sent yet and post every comment twice.
     */
    public function testALeadAlreadyWaitingForItsPushIsNotQueuedTwice(): void
    {
        Queue::fake([CompleteLeadPushJob::class]);
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/create_or_update/*' => $this->stillBeingCreated()]);

        new PushLeadAction($lead)->execute();
        $second = new PushLeadAction($lead)->execute();

        $this->assertSame('deferred', $second['follow_up']);
        Queue::assertPushed(CompleteLeadPushJob::class, 1);
    }

    public function testTheDeferredJobFinishesThePush(): void
    {
        $lead = $this->leadWithContacts();
        $this->fakeRespondIO();

        new CompleteLeadPushJob($lead)->handle();

        Http::assertSent(
            fn (Request $request): bool => str_ends_with($request->url(), '/conversation/status')
                && $request->data() === ['status' => 'open']
        );
    }

    public function testTheDeferredJobWaitsAgainWhileTheContactIsStillNotReady(): void
    {
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/*/conversation/status' => $this->stillBeingCreated()]);

        $job = new CompleteLeadPushJob($lead)->withFakeQueueInteractions();
        $job->handle();

        $job->assertReleased();
    }

    public function testTheDeferredJobFailsOnceItsLastWaitIsOver(): void
    {
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/*/conversation/status' => $this->stillBeingCreated()]);

        $job = new CompleteLeadPushJob($lead)->withFakeQueueInteractions();
        $job->job->attempts = $job->tries;

        $this->expectException(ContactNotReadyException::class);

        $job->handle();
    }

    /**
     * The retry that runs after the conversation was opened: Respond.io refuses to open it again, and
     * that refusal used to fail every retry before the stage, tags and notes were sent.
     */
    public function testARetryFindingTheConversationOpenStillFinishesThePush(): void
    {
        $lead = $this->leadWithContacts();
        $lead->description = 'Wants a quote for twenty units';
        $lead->saveQuietly();

        $this->fakeRespondIO([
            'api.respond.io/v2/contact/*/conversation/status' => Http::response(
                ['code' => 400, 'message' => 'Validation error.'],
                400
            ),
            'api.respond.io/v2/contact/phone*' => Http::response(
                ['id' => 7, 'lifecycle' => null, 'status' => 'open'],
                200
            ),
        ]);

        new CompleteLeadPushJob($lead)->handle();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/conversation/status'));
        Http::assertSent(
            fn (Request $request): bool => str_ends_with($request->url(), '/lifecycle/update')
                && $request->data() === ['name' => 'New Lead']
        );
        $this->assertSame([PushLeadAction::COMMENT_PREFIX . 'Wants a quote for twenty units'], $this->postedComments());
    }

    public function testARefusedOpenStillSetsTheStageAndPostsTheNotes(): void
    {
        $lead = $this->leadWithContacts();
        $lead->description = 'Wants a quote for twenty units';
        $lead->saveQuietly();

        $this->fakeRespondIO([
            'api.respond.io/v2/contact/*/conversation/status' => Http::response(
                ['code' => 400, 'message' => 'Validation error.'],
                400
            ),
        ]);

        $result = new PushLeadAction($lead)->execute();

        $this->assertStringStartsWith('refused: ', $result['follow_up']['conversation']);
        $this->assertSame('New Lead', $result['follow_up']['lifecycle']);
        $this->assertSame(1, $result['follow_up']['notes']);
    }

    /**
     * Respond.io answers 449 to the contact read too, while the contact is still being created.
     */
    public function testAContactNotReadyWhenReadDefersThePush(): void
    {
        Queue::fake([CompleteLeadPushJob::class]);
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/phone*' => $this->stillBeingCreated()]);

        $response = new PushLeadAction($lead)->execute();

        $this->assertSame('deferred', $response['follow_up']);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/lifecycle/update'));
    }

    public function testAContactWithNoLifecycleStageGetsTheNewLeadStage(): void
    {
        $lead = $this->leadWithContacts();
        $this->fakeRespondIO();

        $result = new PushLeadAction($lead)->execute();

        $this->assertSame('New Lead', $result['follow_up']['lifecycle']);
        Http::assertSent(
            fn (Request $request): bool => str_ends_with($request->url(), '/lifecycle/update')
                && $request->data() === ['name' => 'New Lead']
        );
    }

    /**
     * A contact someone already moved along (a customer writing in again) is not sent back to the start.
     */
    public function testAContactAlreadyInALifecycleStageKeepsIt(): void
    {
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO([
            'api.respond.io/v2/contact/*/lifecycle/update' => Http::response([], 200),
            'api.respond.io/v2/contact/phone*' => Http::response(['id' => 7, 'lifecycle' => 'Customer'], 200),
        ]);

        new PushLeadAction($lead)->execute();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/lifecycle/update'));
    }

    /**
     * Stage names belong to the workspace. One that renamed "New Lead" still gets its tags and notes.
     */
    public function testAStageTheWorkspaceDoesNotHaveDoesNotStopThePush(): void
    {
        $lead = $this->leadWithContacts();
        $lead->description = 'Wants a quote for twenty units';
        $lead->saveQuietly();

        $this->fakeRespondIO([
            'api.respond.io/v2/contact/*/lifecycle/update' => Http::response(['message' => 'Stage not found'], 400),
        ]);

        $result = new PushLeadAction($lead)->execute();

        $this->assertNull($result['follow_up']['lifecycle']);
        $this->assertSame(1, $result['follow_up']['notes']);
    }

    public function testTheSignatureTokenIsNotPostedAsAComment(): void
    {
        $lead = $this->leadWithContacts();
        $this->addNote($lead, 'email', "Thanks for writing.\n\n[SIGNATURE]\n\nSee you soon.");
        $this->addNote($lead, 'comment', '[SIGNATURE]');

        $this->fakeRespondIO();

        new PushLeadAction($lead)->execute();

        $comments = $this->postedComments();
        $this->assertContains(PushLeadAction::COMMENT_PREFIX . "Thanks for writing.\n\nSee you soon.", $comments);

        foreach ($comments as $comment) {
            $this->assertStringNotContainsString('[SIGNATURE]', $comment);
        }
    }

    public function testTheLeadDescriptionAndNotesBecomeCommentsOnce(): void
    {
        $lead = $this->leadWithContacts();
        $lead->description = 'Wants a quote for twenty units';
        $lead->saveQuietly();

        $this->addNote($lead, 'comment', 'Called, asked to be reached after six');
        // What Respond.io told us is theirs already; sending it back would echo forever.
        $this->addNote($lead, 'respondio-comment', 'Typed in the Respond.io inbox');
        $this->addNote($lead, 'respondio-call', 'Call inbound (completed)');

        $this->fakeRespondIO();

        $first = new PushLeadAction($lead)->execute();
        $second = new PushLeadAction($lead->fresh())->execute();

        $this->assertSame(2, $first['follow_up']['notes']);
        $this->assertSame(0, $second['follow_up']['notes']);

        $this->assertSame(
            [
                PushLeadAction::COMMENT_PREFIX . 'Wants a quote for twenty units',
                PushLeadAction::COMMENT_PREFIX . 'Called, asked to be reached after six',
            ],
            $this->postedComments()
        );
    }

    public function testADescriptionIsNotPostedAgainOnALeadWithNoNotes(): void
    {
        $lead = $this->leadWithContacts();
        $lead->description = 'Wants a quote for twenty units';
        $lead->saveQuietly();
        $this->fakeRespondIO();

        new PushLeadAction($lead)->execute();
        new PushLeadAction($lead->fresh())->execute();

        $this->assertCount(1, $this->postedComments());
    }

    public function testALeadWithNoDescriptionPostsWhatTheCustomerWroteOnTheForm(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(PushLeadAction::FORM_MESSAGE_FIELD, 'Is the grey sedan still available?');
        $this->fakeRespondIO();

        $result = new PushLeadAction($lead)->execute();

        $this->assertSame(1, $result['follow_up']['notes']);
        $this->assertSame(
            [PushLeadAction::COMMENT_PREFIX . 'Is the grey sedan still available?'],
            $this->postedComments()
        );
    }

    public function testADescriptionIsPostedInPlaceOfTheFormMessage(): void
    {
        $lead = $this->leadWithContacts();
        $lead->description = 'Wants a quote for twenty units';
        $lead->saveQuietly();
        $lead->set(PushLeadAction::FORM_MESSAGE_FIELD, 'Is the grey sedan still available?');
        $this->fakeRespondIO();

        new PushLeadAction($lead)->execute();

        $this->assertSame([PushLeadAction::COMMENT_PREFIX . 'Wants a quote for twenty units'], $this->postedComments());
    }

    public function testALongNoteIsSplitToFitOneComment(): void
    {
        $lead = $this->leadWithContacts();
        $this->addNote($lead, 'comment', str_repeat('a', 1500));
        $this->fakeRespondIO();

        new PushLeadAction($lead)->execute();

        $lengths = array_map(mb_strlen(...), $this->postedComments());

        $this->assertCount(2, $lengths);
        $this->assertLessThanOrEqual(1000, max($lengths));
    }

    public function testANoteTooLongForThreeCommentsIsCutWithAMarker(): void
    {
        $lead = $this->leadWithContacts();
        $this->addNote($lead, 'comment', str_repeat('a', 5000));
        $this->fakeRespondIO();

        new PushLeadAction($lead)->execute();

        $comments = $this->postedComments();

        $this->assertCount(3, $comments);
        $this->assertLessThanOrEqual(1000, max(array_map(mb_strlen(...), $comments)));
        $this->assertStringEndsWith(PushLeadAction::TRUNCATION_MARKER, end($comments));
    }

    public function testTheFirstMessageIsEmailedOnceWhenTheRuleNamesAChannel(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(
            LeadConfigurationEnum::FIRST_MESSAGE->value,
            "Hi! Thanks for writing in.\n\n" . SmsOptOutNoticeService::NOTICE
        );
        $this->fakeRespondIO();

        $first = new PushLeadAction($lead, firstMessageChannelId: 4321)->execute();
        $second = new PushLeadAction($lead->fresh(), firstMessageChannelId: 4321)->execute();

        $this->assertSame('sent', $first['follow_up']['first_message']);
        $this->assertSame('already_sent', $second['follow_up']['first_message']);

        $sent = $this->sentMessages();

        $this->assertCount(1, $sent);
        $this->assertSame(4321, $sent[0]['channelId']);
        $this->assertSame('email', $sent[0]['message']['type']);
        $this->assertSame('Hi! Thanks for writing in.', $sent[0]['message']['text']);
        $this->assertNotSame('', $sent[0]['message']['subject']);
    }

    /**
     * The agent that writes the greeting closes its SMS copy with an opt-out line in its own words.
     */
    public function testAnOptOutLineTheAgentWroteIsLeftOutOfTheEmail(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(
            LeadConfigurationEnum::FIRST_MESSAGE->value,
            "Hi! Thanks for writing in.\n\nReply STOP anytime to end."
        );
        $this->fakeRespondIO();

        new PushLeadAction($lead, firstMessageChannelId: 4321)->execute();

        $this->assertSame('Hi! Thanks for writing in.', $this->sentMessages()[0]['message']['text']);
    }

    public function testNothingIsSentToTheCustomerUnlessTheRuleNamesAChannel(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(LeadConfigurationEnum::FIRST_MESSAGE->value, 'Hi! Thanks for writing in.');
        $this->fakeRespondIO();

        $result = new PushLeadAction($lead)->execute();

        $this->assertNull($result['follow_up']['first_message']);
        $this->assertSame([], $this->sentMessages());
    }

    /**
     * A rule param left empty reaches the action as 0, which is no channel.
     */
    public function testAnEmptyChannelParamSendsNothingToTheCustomer(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(LeadConfigurationEnum::FIRST_MESSAGE->value, 'Hi! Thanks for writing in.');
        $this->fakeRespondIO();

        $result = new PushLeadAction($lead, firstMessageChannelId: 0)->execute();

        $this->assertNull($result['follow_up']['first_message']);
        $this->assertSame([], $this->sentMessages());
    }

    /**
     * A job queued by the release before this one carries no channel property at all.
     */
    public function testADeferredJobQueuedWithoutAChannelStillFinishesThePush(): void
    {
        $lead = $this->leadWithContacts();
        $this->fakeRespondIO();

        $job = new ReflectionClass(CompleteLeadPushJob::class)->newInstanceWithoutConstructor();
        $job->__unserialize(['lead' => $lead, 'lifecycleStage' => null]);
        $job->handle();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/conversation/status'));
        $this->assertSame([], $this->sentMessages());
    }

    /**
     * The greeting is written by another step of the workflow; a push that runs before it sends on a later push.
     */
    public function testAFirstMessageNotWrittenYetIsLeftForALaterPush(): void
    {
        $lead = $this->leadWithContacts();
        $this->fakeRespondIO();

        $result = new PushLeadAction($lead, firstMessageChannelId: 4321)->execute();

        $this->assertSame('not_written_yet', $result['follow_up']['first_message']);
        $this->assertSame([], $this->sentMessages());
    }

    public function testAContactWithNoEmailIsNotSentTheFirstMessage(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(LeadConfigurationEnum::FIRST_MESSAGE->value, 'Hi! Thanks for writing in.');
        $lead->people->getEmails()->each->delete();
        $this->fakeRespondIO();

        $result = new PushLeadAction($lead, firstMessageChannelId: 4321)->execute();

        $this->assertSame('no_email', $result['follow_up']['first_message']);
        $this->assertSame([], $this->sentMessages());
    }

    public function testARefusedFirstMessageIsReportedAndDoesNotFailThePush(): void
    {
        $lead = $this->leadWithContacts();
        $lead->set(LeadConfigurationEnum::FIRST_MESSAGE->value, 'Hi! Thanks for writing in.');

        $this->fakeRespondIO([
            'api.respond.io/v2/contact/*/message' => Http::response(['message' => 'Channel not found'], 400),
        ]);

        $result = new PushLeadAction($lead, firstMessageChannelId: 4321)->execute();

        $this->assertStringStartsWith('refused: ', $result['follow_up']['first_message']);
        $this->assertSame('New Lead', $result['follow_up']['lifecycle']);
    }

    public function testADeferredPushKeepsTheFirstMessageChannel(): void
    {
        Queue::fake([CompleteLeadPushJob::class]);
        $lead = $this->leadWithContacts();

        $this->fakeRespondIO(['api.respond.io/v2/contact/create_or_update/*' => $this->stillBeingCreated()]);

        new PushLeadAction($lead, firstMessageChannelId: 4321)->execute();

        Queue::assertPushed(
            CompleteLeadPushJob::class,
            fn (CompleteLeadPushJob $job): bool => $job->firstMessageChannelId === 4321
        );
    }

    private function leadWithContacts(): Lead
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        // Company setting takes precedence over the app one, which other tests in the suite
        // also write — paratest runs them concurrently against the same app row.
        $company->set(ConfigurationEnum::BEARER_TOKEN->value, 'test-bearer-token');

        $people = People::factory()
            ->withAppId($app->getId())
            ->withUserId($user->getId())
            ->withCompanyId($company->getId())
            ->withContacts(canUseFakeInfo: false)
            ->create();

        return Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create();
    }

    private function addNote(Lead $lead, string $verb, string $text): void
    {
        $channel = $lead->notes ?? new CreateEntityNotesChannelAction($lead)->execute();

        $message = new CreateMessageAction(
            new MessageInput(
                app: $lead->app,
                company: $lead->company,
                user: $lead->user,
                type: MessageTypeService::getOrCreate($lead->app, $verb),
                message: ['content' => $text],
            ),
        )->execute();

        $channel->addMessage($message);
        $lead->unsetRelation('notes');
    }

    /**
     * @return array<int, string>
     */
    private function postedComments(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/comment'))
            ->map(fn (array $pair): string => (string) $pair[0]->data()['text'])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sentMessages(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/message'))
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values()
            ->all();
    }

    private function stillBeingCreated(): PromiseInterface
    {
        return Http::response(['code' => 449, 'message' => self::QUEUED_MESSAGE], 449);
    }

    /**
     * Every Respond.io call answers 200 unless the test says otherwise; the first match wins, so
     * the test's own answers go ahead of the defaults.
     *
     * @param array<string, mixed> $responses
     */
    private function fakeRespondIO(array $responses = []): void
    {
        Http::fake($responses + [
            'api.respond.io/v2/contact/create_or_update/*' => Http::response(['contactId' => 7], 200),
            'api.respond.io/v2/contact/*/conversation/status' => Http::response(['contactId' => 7], 200),
            'api.respond.io/v2/contact/*/lifecycle/update' => Http::response(['code' => 200], 200),
            'api.respond.io/v2/contact/*/tag' => Http::response(['contactId' => 7], 200),
            'api.respond.io/v2/contact/*/comment' => Http::response(['contactId' => 7], 200),
            'api.respond.io/v2/contact/*/message' => Http::response(['messageId' => 99], 200),
            'api.respond.io/v2/contact/phone*' => Http::response(['id' => 7, 'lifecycle' => null], 200),
        ]);
    }
}
