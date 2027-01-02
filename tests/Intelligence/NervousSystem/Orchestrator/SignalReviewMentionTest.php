<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Support\Facades\Queue;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Jobs\ProcessMessageMentionsJob;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Actions\CreateMessageTypeAction;
use Kanvas\Social\MessagesTypes\DataTransferObject\MessageTypeInput;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Stubs\Intelligence\SignalReviewAgentStub;

final class SignalReviewMentionTest extends SignalReviewTestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([false, 'Create a lead for contact@example.test'])]
    #[TestWith([false, 'Send topic one to @former-member'])]
    #[TestWith([false, 'Send topic one to the Orchard rollout project.', true])]
    public function testHumanReplyRoutesThroughTheProjectAgent(
        bool $mention,
        string $instruction = 'Send topic one to the Orchard rollout project.',
        bool $nested = false,
    ): void {
        $app = $this->receiver->app;
        $company = $this->receiver->company;
        $inbox = $this->provision();
        $agent = $this->agentOfType($company, SignalReviewAgentStub::class);
        $author = Users::factory()->create();
        $company->associateUserApp($author, $app, 1);
        $profile = $this->testUser()->getAppProfile($app)->replicate();
        $profile->users_id = $author->getId();
        $profile->email = $author->email;
        $profile->displayname = 'review-' . uniqid();
        $profile->saveOrFail();
        $agent->user_id = $author->id;
        $agent->saveOrFail();
        $inbox->agent_id = $agent->id;
        $inbox->saveOrFail();
        $this->receiver->configuration = ['orchestrator_agent_id' => $agent->id] + $this->receiver->configuration;
        $this->receiver->saveQuietly();
        $destination = $this->project('Orchard rollout');
        $review = $this->hold();
        $card = Message::findOrFail($review->approval_message_id);
        $this->assertStringContainsString('@' . $profile->displayname, $card->contentText());
        $this->assertSame(0, $destination->defaultChannel->messages()->count());
        Queue::assertNotPushed(ProcessMessageMentionsJob::class);

        if (str_contains($instruction, '@former-member')) {
            $membership = $company->associateUserApp(Users::factory()->create(), $app, 1);
            $membership->displayname = 'former-member';
            $membership->is_deleted = true;
            $membership->saveQuietly();
        }

        $post = function (Message $parent, Users $user, string $text) use ($app, $company, $author): Message {
            $create = new CreateMessageAction(new MessageInput(
                app: $app,
                company: $company,
                user: $user,
                type: new CreateMessageTypeAction(new MessageTypeInput(
                    $app->getId(),
                    0,
                    'note',
                    'note',
                ))->execute(),
                message: ['content' => $text, 'from_ia' => $user === $author],
                parent_id: $parent->getId(),
            ));
            $create->runWorkflow = false;

            return $create->execute();
        };
        $parent = $nested ? $post($card, $author, 'Which project?') : $card;
        Queue::fake();
        $reply = $post($parent, $this->testUser(), ($mention ? "@{$profile->displayname} " : '') . $instruction);
        Queue::pushed(ProcessMessageMentionsJob::class)->sole()->handle();
        $wake = Queue::pushed(WakeAgentForProjectJob::class)->sole();
        $this->assertSame($reply->getId(), $wake->mentionMessageId);
        $wake->handle();
        $this->assertSame('resolved', $review->refresh()->state);
        $this->assertSame($this->testUser()->id, $review->items()->sole()->resolver_id);
        $this->assertSame(1, $destination->defaultChannel->messages()->count());
    }
}
