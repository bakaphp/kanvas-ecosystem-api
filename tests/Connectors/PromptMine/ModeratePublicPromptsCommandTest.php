<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Baka\Http\SafeUrlFetcher;
use Baka\Search\Jobs\TenantAwareMakeSearchable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\TestWith;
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

    #[TestWith(['.png'])]
    #[TestWith([' of my cat.jpg'])]
    public function testAnExplicitAttachedPictureIsCaught(string $restOfItsName): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'a harmless prompt']);
        $root->addFileFromUrl('https://cdn.example.com/' . self::EXPLICIT_TEXT . $restOfItsName, 'image');

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
    }

    #[TestWith(['clip.m4v', 'm4v'])]
    #[TestWith(['clip.avi', 'avi'])]
    #[TestWith(['clip.m4v#t=1', 'm4v'])]
    #[TestWith(['download/42', 'mp4'])]
    public function testAnAttachedVideoIsCheckedAsAVideo(string $path, string $savedType): void
    {
        $this->fakeModeration();
        $fetched = [];
        SafeUrlFetcher::fake(function (string $url) use (&$fetched): string {
            $fetched[] = $url;

            throw new RuntimeException('The file is gone');
        });
        $root = $this->createPromptMessage(['prompt' => 'a harmless prompt']);
        $this->attach($root, "https://cdn.example.com/{$path}", $savedType);

        $this->runCommand($root);

        $this->assertSame(["https://cdn.example.com/{$path}"], $fetched);
    }

    public function testAnAttachedFileOfAnUnknownTypeIsNotSkipped(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'a harmless prompt']);
        $this->attach($root, 'https://cdn.example.com/' . self::EXPLICIT_TEXT, 'unknown');

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
    }

    public function testAnAttachedDocumentIsNotSentToTheImageCheck(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'a harmless prompt']);
        $this->attach($root, 'https://cdn.example.com/' . self::EXPLICIT_TEXT . '.pdf', 'pdf');

        $this->runCommand($root, apply: true);

        $this->assertSame(1, (int) $root->fresh()->is_public);
        Http::assertSentCount(1);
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

    public function testAScanByDateFindsAPublicRemixUnderAPromptThatIsAlreadyPrivate(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story'], isPublic: 0);
        $remix = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT], parentId: $root->getId());
        Message::where('id', $remix->getId())->update(['users_id' => Users::factory()->create()->getId()]);
        // Far ahead, so the scan reads this thread and nothing else in the database.
        Message::where('id', $root->getId())->update(['created_at' => '2037-01-01 10:00:00']);

        $this->artisan(self::COMMAND, [
            'app_id' => app(Apps::class)->getId(),
            '--since' => '2037-01-01',
            '--apply' => true,
        ])->assertSuccessful();

        $this->assertSame(0, (int) $remix->fresh()->is_public);
        $this->assertArrayNotHasKey('nsfw_flag', $root->fresh()->message, 'Nothing of the original was public');
    }

    public function testAScanByDateFindsAPublicRemixUnderMessagesTheirAuthorDeleted(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT]);
        $reply = $this->createPromptMessage(['prompt' => 'a follow-up'], parentId: $root->getId());
        $remix = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT], parentId: $reply->getId());
        Message::where('id', $remix->getId())->update(['users_id' => Users::factory()->create()->getId()]);
        Message::where('id', $root->getId())->update(['created_at' => '2037-02-01 10:00:00']);
        Message::whereIn('id', [$root->getId(), $reply->getId()])->delete();

        $this->artisan(self::COMMAND, [
            'app_id' => app(Apps::class)->getId(),
            '--since' => '2037-02-01',
            '--apply' => true,
        ])->assertSuccessful();

        $this->assertSame(0, (int) $remix->fresh()->is_public);
        $deleted = Message::withTrashed()->findOrFail($root->getId());
        $this->assertTrue($deleted->is_deleted);
        $this->assertArrayNotHasKey('nsfw_flag', $deleted->message, 'A deleted message is not touched');
    }

    public function testAMessageWhoseJsonWasEncodedTwiceIsCheckedAndKeepsItsContent(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'placeholder']);
        $body = json_encode(json_encode(['prompt' => self::EXPLICIT_TEXT, 'title' => 'Señal "uno"']));
        Message::where('id', $root->getId())->toBase()->update(['message' => $body]);

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
        $this->assertSame(
            ['prompt' => self::EXPLICIT_TEXT, 'title' => 'Señal "uno"', 'nsfw_flag' => true],
            $root->fresh()->message
        );
    }

    public function testAPlainTextMessageIsCheckedAndKeepsItsText(): void
    {
        $this->fakeModeration();
        $root = $this->createPromptMessage(['prompt' => 'placeholder']);
        Message::where('id', $root->getId())->toBase()->update(['message' => json_encode(self::EXPLICIT_TEXT)]);

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
        $this->assertSame(self::EXPLICIT_TEXT, $root->fresh()->message);
    }

    public function testARunThatStoppedBeforeRenewingTheOriginalIsCompletedByTheNextOne(): void
    {
        $this->fakeModeration();
        Queue::fake();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story']);
        $remix = $this->createPromptMessage(
            ['prompt' => self::EXPLICIT_TEXT, 'nsfw_flag' => true],
            isPublic: 0,
            parentId: $root->getId()
        );
        Message::where('id', $remix->getId())->update(['users_id' => Users::factory()->create()->getId()]);
        $this->startSearchJobs();

        $this->runCommand($root);
        $this->assertSame(0, $this->searchJobsFor($root), 'A dry run changes nothing');

        $this->runCommand($root, apply: true);
        $this->assertSame(1, $this->searchJobsFor($root));
    }

    public function testHidingARemixRenewsTheSearchRecordOfTheOriginal(): void
    {
        $this->fakeModeration();
        Queue::fake();
        $root = $this->createPromptMessage(['prompt' => 'tell me a story']);
        $remix = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT], parentId: $root->getId());
        Message::where('id', $remix->getId())->update(['users_id' => Users::factory()->create()->getId()]);
        $this->startSearchJobs();

        $this->runCommand($root, apply: true);

        $this->assertSame(1, $this->searchJobsFor($root));
    }

    public function testAnEditMadeDuringTheCheckIsKept(): void
    {
        $root = $this->createPromptMessage(['prompt' => self::EXPLICIT_TEXT, 'title' => 'The old title']);
        Http::fake([self::MODERATION_ENDPOINT => function () use ($root) {
            Message::findOrFail($root->getId())
                ->update(['message' => ['prompt' => self::EXPLICIT_TEXT, 'title' => 'The new title']]);

            return Http::response(['results' => [$this->moderationResult(sexual: true)]]);
        }]);

        $this->runCommand($root, apply: true);

        $this->assertSame(0, (int) $root->fresh()->is_public);
        $this->assertSame(
            ['prompt' => self::EXPLICIT_TEXT, 'title' => 'The new title', 'nsfw_flag' => true],
            $root->fresh()->message
        );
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

    /**
     * A new search job for the same record is not queued until the last one starts, so the ones so far have to.
     */
    private function startSearchJobs(): void
    {
        $lock = new UniqueLock(app(Cache::class));
        Queue::pushed(TenantAwareMakeSearchable::class)->each(fn ($job) => $lock->release($job));
        Queue::fake();
    }

    private function searchJobsFor(Message $message): int
    {
        return Queue::pushed(
            TenantAwareMakeSearchable::class,
            fn (TenantAwareMakeSearchable $job): bool => $job->models->contains($message)
        )->count();
    }

    private function attach(Message $message, string $url, string $savedType): void
    {
        $message->addFileFromUrl($url, 'media');
        Filesystem::where('url', $url)->update(['file_type' => $savedType]);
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
