<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use RuntimeException;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\TestCase;

final class ModeratePublicPromptsCommandTest extends TestCase
{
    use CreatesPromptMessages;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'social'];

    private const string COMMAND = 'kanvas:prompt-moderate-public-content';
    private const string MODERATION_ENDPOINT = 'https://api.openai.com/v1/moderations';
    private const string EXPLICIT_TEXT = 'EXPLICIT-TEXT';

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.providers.openai.key' => 'test-openai-key']);
        Http::preventStrayRequests();
    }

    public function testItNeedsIdsOrADateToBoundTheScan(): void
    {
        Http::fake();

        $this->artisan(self::COMMAND, ['app_id' => app(Apps::class)->getId()])->assertFailed();

        Http::assertNothingSent();
    }

    public function testADryRunChangesNothing(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT]);
        $child = $this->createPromptMessage(['nugget' => 'a reply'], parentId: $root->getId());

        $this->runCommand($root);

        $this->assertSame(1, (int) $root->fresh()->is_public);
        $this->assertSame(1, (int) $child->fresh()->is_public);
        $this->assertArrayNotHasKey('nsfw_flag', $root->fresh()->message);
    }

    public function testApplyMakesAFlaggedPromptAndItsChildrenPrivate(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT]);
        $child = $this->createPromptMessage(['nugget' => 'a harmless reply'], parentId: $root->getId());
        $sibling = $this->createPromptMessage(['video' => ''], parentId: $root->getId());

        $this->runCommand($root, apply: true);

        foreach ([$root, $child, $sibling] as $message) {
            $this->assertSame(0, (int) $message->fresh()->is_public, 'A flagged prompt takes every child down with it');
            $this->assertTrue($message->fresh()->message['nsfw_flag']);
        }
    }

    public function testAnExplicitTextReplyUnderAHarmlessPromptIsCaught(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story']);
        $reply = $this->createPromptMessage([
            'nugget' => self::EXPLICIT_TEXT,
            'title' => 'A story',
        ], parentId: $root->getId());
        $chatReply = $this->createPromptMessage([
            'chat_history' => [
                ['role' => 'user', 'content' => 'tell me a story'],
                ['role' => 'assistant', 'content' => self::EXPLICIT_TEXT . ' in a chat history'],
            ],
        ], parentId: $root->getId());

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
        $this->assertSame(0, (int) $reply->fresh()->is_public);
        $this->assertSame(0, (int) $chatReply->fresh()->is_public);
    }

    public function testAnAssistantChatHistoryEntryAloneIsCaught(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story']);
        $this->createPromptMessage([
            'chat_history' => [
                ['role' => 'user', 'content' => 'tell me a story'],
                ['role' => 'assistant', 'content' => self::EXPLICIT_TEXT],
            ],
        ], parentId: $root->getId());

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
    }

    public function testAnExplicitReplyDeepInTheThreadTakesTheWholePostDown(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story']);
        $remix = $this->createPromptMessage(['prompt' => 'tell it again'], parentId: $root->getId());
        $reply = $this->createPromptMessage(['nugget' => self::EXPLICIT_TEXT], parentId: $remix->getId());

        $this->runCommand($root, apply: true);

        foreach ([$root, $remix, $reply] as $message) {
            $this->assertSame(0, (int) $message->fresh()->is_public);
        }
    }

    public function testAnotherUsersExplicitRemixNeverHidesTheOriginal(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story']);
        $remix = $this->createPromptMessage(['prompt' => 'tell it again'], parentId: $root->getId());
        $reply = $this->createPromptMessage(['nugget' => self::EXPLICIT_TEXT], parentId: $remix->getId());
        Message::whereIn('id', [$remix->getId(), $reply->getId()])
            ->update(['users_id' => Users::factory()->create()->getId()]);

        $this->runCommand($root, apply: true);

        $this->assertSame(1, (int) $root->fresh()->is_public);
        $this->assertSame(0, (int) $remix->fresh()->is_public);
        $this->assertSame(0, (int) $reply->fresh()->is_public);
    }

    public function testAFailedTakedownLeavesTheRootPublicSoTheNextScanFindsIt(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT]);
        $child = $this->createPromptMessage(['nugget' => 'a reply'], parentId: $root->getId());
        Message::saving(fn (Message $message) => $message->getId() === $child->getId()
            ? throw new RuntimeException('The database is down')
            : null);

        try {
            $this->runCommand($root, apply: true);
            $this->fail('The failed save must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('The database is down', $e->getMessage());
        }

        $this->assertSame(1, (int) $root->fresh()->is_public);
        $this->assertSame(1, (int) $child->fresh()->is_public);
    }

    public function testAMessageThatCouldNotBeCheckedStaysPublic(): void
    {
        Http::fake([self::MODERATION_ENDPOINT => Http::response(['error' => 'down'], 500)]);
        $root = $this->createPromptMessage(['prompt' => 'a giraffe in a city']);
        $child = $this->createPromptMessage(['nugget' => 'a reply'], parentId: $root->getId());

        $this->runCommand($root, apply: true);

        $this->assertSame(1, (int) $root->fresh()->is_public);
        $this->assertSame(1, (int) $child->fresh()->is_public);
    }

    public function testAnotherAppsMessageIsNeverTouched(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT]);
        Message::where('id', $root->getId())->update(['apps_id' => app(Apps::class)->getId() + 100000]);

        $this->runCommand($root, apply: true);

        $this->assertSame(1, (int) Message::where('id', $root->getId())->value('is_public'));
        Http::assertNothingSent();
    }

    private function runCommand(Message $message, bool $apply = false): void
    {
        $arguments = ['app_id' => app(Apps::class)->getId(), '--ids' => (string) $message->getId()];

        if ($apply) {
            $arguments['--apply'] = true;
        }

        $this->artisan(self::COMMAND, $arguments)->assertSuccessful();
    }

    private function fakeModeration(): void
    {
        Http::fake([self::MODERATION_ENDPOINT => fn (Request $request) => Http::response(['results' => [
            $this->moderationResult(str_contains((string) json_encode($request['input']), self::EXPLICIT_TEXT)),
        ]])]);
    }

    /**
     * @return array<string, mixed>
     */
    private function moderationResult(bool $sexual): array
    {
        return [
            'flagged' => $sexual,
            'categories' => ['sexual' => $sexual, 'sexual/minors' => false],
            'category_scores' => ['sexual' => $sexual ? 0.97 : 0.01, 'sexual/minors' => 0.0],
        ];
    }
}
