<?php

declare(strict_types=1);

namespace Tests\Social\Integration;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Enums\AgentMessageTypeEnum;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\Actions\ParseMessageMentionsAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Events\MessageMentionsStoredEvent;
use Kanvas\Social\Messages\Jobs\ProcessMessageMentionsJob;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Tests\TestCase;

class ParseMessageMentionsActionTest extends TestCase
{
    private function makeMessage(string $content, bool $fromIa = false, string $verb = 'note'): Message
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        $action = new CreateMessageAction(
            new MessageInput(
                app: $app,
                company: $company,
                user: $user,
                type: MessageTypeService::getOrCreate($app, $verb),
                message: ['content' => $content, 'from_ia' => $fromIa],
                is_public: 1,
            ),
        );
        $action->runWorkflow = false;

        return $action->execute();
    }

    private function nameCurrentUser(string $displayname): int
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        UsersAssociatedApps::where('users_id', $user->getId())
            ->where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->update(['displayname' => $displayname]);

        return $user->getId();
    }

    public function testResolvesMentionWithOnlyAnAppWideProfile(): void
    {
        Event::fake([MessageMentionsStoredEvent::class]);
        Bus::fake([ProcessMessageMentionsJob::class]);
        $app = app(Apps::class);
        $target = Users::factory()->create();
        $profile = auth()->user()->getAppProfile($app)->replicate();
        $profile->users_id = $target->getId();
        $profile->companies_id = 0;
        $profile->email = $target->email;
        $profile->displayname = 'target-' . $target->getId();
        $profile->saveOrFail();

        $message = $this->makeMessage("Please review @{$profile->displayname}");
        $this->assertFalse(UsersAssociatedApps::query()->fromApp($app)->fromCompany($message->companies_id)
            ->where('users_id', $target->getId())->exists());
        $this->assertSame([$target->getId()], new ParseMessageMentionsAction($message)->execute());
        Event::assertDispatched(MessageMentionsStoredEvent::class);
    }

    public function testOrdinaryReplyWithoutMentionsDoesNotQueueMentionProcessing(): void
    {
        Bus::fake([ProcessMessageMentionsJob::class]);
        $parent = $this->makeMessage('Ordinary discussion');
        $this->postPlainReply($parent);

        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
    }

    public function testUnavailableApprovalHandlerDoesNotBlockAReplyOrQueueProcessing(): void
    {
        Bus::fake([ProcessMessageMentionsJob::class]);
        $parent = $this->makeMessage('Pending request');
        $parent->addMessage(['approval' => ['status' => 'pending', 'handler' => 'MissingApprovalHandler']]);
        $parent->setLock();
        $this->postPlainReply($parent);

        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
    }

    private function postPlainReply(Message $parent): void
    {
        $reply = new CreateMessageAction(new MessageInput(
            app: $parent->app,
            company: $parent->company,
            user: $parent->user,
            type: $parent->messageType,
            message: ['content' => 'Thanks for the update'],
            parent_id: $parent->getId(),
        ));
        $reply->runWorkflow = false;
        $reply->execute();
    }

    public function testResolvesAndStoresMentionByDisplayname(): void
    {
        Event::fake([MessageMentionsStoredEvent::class]);
        $userId = $this->nameCurrentUser('MentionTarget');

        $message = $this->makeMessage('hey @MentionTarget can you look at this');
        $result = new ParseMessageMentionsAction($message)->execute();

        $this->assertContains($userId, $result);
        $this->assertContains($userId, (array) $message->get('mentions'));
        $this->assertTrue($message->tags()->exists());
        Event::assertDispatched(MessageMentionsStoredEvent::class);
    }

    public function testResolvesAHandleTheEditorWrappedInItsOwnTag(): void
    {
        Event::fake([MessageMentionsStoredEvent::class]);
        $userId = $this->nameCurrentUser('jessicapmkanvas');

        $message = $this->makeMessage('<p>@<strong>jessicapmkanvas there?</strong></p>');
        $result = new ParseMessageMentionsAction($message)->execute();

        $this->assertSame([$userId], $result);
        Event::assertDispatched(MessageMentionsStoredEvent::class);
    }

    public function testExtractsMentionFromARawStringBody(): void
    {
        Event::fake([MessageMentionsStoredEvent::class]);
        $userId = $this->nameCurrentUser('StringHandle');

        // Some apps store the body as a raw (HTML) string, not a {content} object.
        $message = $this->makeMessage('placeholder');
        DB::connection($message->getConnectionName())->table('messages')
            ->where('id', $message->getId())
            ->update(['message' => '<p>@StringHandle yo u free?</p>']);
        $message = $message->fresh();

        // getMessage() can't see a non-object body; contentText() must recover it.
        $this->assertSame([], $message->getMessage());
        $this->assertStringContainsString('@StringHandle', $message->contentText());

        $result = new ParseMessageMentionsAction($message)->execute();

        $this->assertContains($userId, $result);
        Event::assertDispatched(MessageMentionsStoredEvent::class);
    }

    public function testRawStringBodyIsPreservedAfterParsing(): void
    {
        $this->nameCurrentUser('StringHandle');

        $message = $this->makeMessage('placeholder');
        DB::connection($message->getConnectionName())->table('messages')
            ->where('id', $message->getId())
            ->update(['message' => '<p>@StringHandle yo u free?</p>']);
        $message = $message->fresh();

        new ParseMessageMentionsAction($message)->execute();

        // The original text must survive — parsing records mentions out-of-band.
        $this->assertStringContainsString('@StringHandle', $message->fresh()->contentText());
    }

    public function testNoMentionWhenNoDisplaynameMatches(): void
    {
        $this->nameCurrentUser('MentionTarget');

        $message = $this->makeMessage('hey @Nobody are you around');
        $result = new ParseMessageMentionsAction($message)->execute();

        $this->assertSame([], $result);
        $this->assertArrayNotHasKey('mentions', $message->fresh()->getMessage());
    }

    public function testCreatingMentionMessageDispatchesTheJob(): void
    {
        Bus::fake([ProcessMessageMentionsJob::class]);

        $this->makeMessage('hey @Someone please');

        Bus::assertDispatched(ProcessMessageMentionsJob::class);
    }

    public function testAgentAuthoredMessageStillParsesSoItCanNotifyHumans(): void
    {
        // Agent (from_ia) messages ARE parsed now — an agent must be able to @mention a human to
        // notify them. Agent-to-agent hops are bounded by RespondToAgentMentionListener's budget,
        // not by this dispatch decision.
        Bus::fake([ProcessMessageMentionsJob::class]);

        $this->makeMessage('@Someone from the agent', fromIa: true);

        Bus::assertDispatched(ProcessMessageMentionsJob::class);
    }

    /**
     * The compaction note quotes the conversation it summarized, handles included, so parsing it
     * would ping every human named in it and wake the agent that wrote it with its own summary —
     * which summarizes again, posts again, and loops until the hop budget runs out (project 23).
     */
    public function testAnAgentSummaryNoteIsNeverParsedForMentions(): void
    {
        Bus::fake([ProcessMessageMentionsJob::class]);

        $this->makeMessage('Max (@kaioken) asked @rovenpm to track the notes.', fromIa: true, verb: AgentMessageTypeEnum::AGENT_SUMMARY->value);

        Bus::assertNotDispatched(ProcessMessageMentionsJob::class);
    }
}
