<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Baka\Http\SafeUrlFetcher;
use Baka\Search\Jobs\TenantAwareMakeSearchable;
use Closure;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Agents\VideoReviewAgent;
use Kanvas\Connectors\PromptMine\Enums\CustomFieldEnum;
use Kanvas\Connectors\PromptMine\Notifications\VideoProcessingPushNotification;
use Kanvas\Connectors\PromptMine\Services\VideoProcessingService;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Social\Tags\Models\TagEntity;
use Kanvas\Users\Models\UsersAssociatedApps;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\Connectors\PromptMine\Concerns\MakesTestVideos;
use Tests\TestCase;

#[Group('serial')]
final class VideoProcessingModerationTest extends TestCase
{
    use CreatesPromptMessages;
    use DatabaseTransactions;
    use MakesTestVideos;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string ENDPOINT = 'https://api.openai.com/v1/moderations';

    private mixed $previousOrderCredits = null;
    private mixed $previousVideoApiUrl = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $this->previousVideoApiUrl = $app->get('PROMPT_VIDEO_API_URL');
        $app->set('PROMPT_VIDEO_API_URL', 'https://video-proxy.test');
        $this->previousOrderCredits = auth()->user()->get('order_credits');
        config(['ai.providers.openai.key' => 'test-openai-key']);
        Notification::fake();
        Http::preventStrayRequests();
        $path = $this->makeVideo(seconds: 8);
        $video = (string) file_get_contents($path);
        @unlink($path);
        SafeUrlFetcher::fake(fn (string $url): string => $video);
    }

    protected function tearDown(): void
    {
        $app = app(Apps::class);
        $this->previousVideoApiUrl === null
            ? $app->del('PROMPT_VIDEO_API_URL')
            : $app->set('PROMPT_VIDEO_API_URL', $this->previousVideoApiUrl);

        $user = auth()->user();
        $this->previousOrderCredits === null
            ? $user->del('order_credits')
            : $user->set('order_credits', $this->previousOrderCredits);

        parent::tearDown();
    }

    public function testAVideoTheAgentRejectsIsNeitherPublishedNorStored(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        VideoReviewAgent::fake([$this->agentAnswer('reject', 'violence')])->preventStrayPrompts();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();

        $this->completeVideo($prompt);

        $prompt->refresh();
        $this->assertSame(0, (int) $prompt->is_public);
        $this->assertSame('BLOCKED', $prompt->message['video_processing_status']);
        $this->assertTrue($prompt->message['nsfw_flag']);
        $this->assertSame('Video rejected by content moderation: violence', $prompt->message['nsfw_reason']);
        $this->assertSame('blocked', $prompt->get(CustomFieldEnum::VIDEO_REVIEW->value)['verdict']);
        $this->assertSame('violence', $prompt->get(CustomFieldEnum::VIDEO_REVIEW->value)['category']);
        $this->assertArrayNotHasKey('ai_video', $prompt->message);
        $this->assertTrue($response->fresh()->message['nsfw_flag']);
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 1]],
            auth()->user()->fresh()->get('order_credits'),
            'A blocked video keeps its charge'
        );
    }

    public function testAVideoTheAgentCouldNotReviewIsFailedNotPublished(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        VideoReviewAgent::fake(fn () => throw new RuntimeException('Bedrock is down'));
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();

        $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);

        $prompt->refresh();
        $this->assertSame(0, (int) $prompt->is_public);
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertArrayNotHasKey('nsfw_flag', $prompt->message);
        $this->assertArrayNotHasKey('ai_video', $prompt->message);
        $this->assertTrue($response->fresh()->message['error']);
        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 2]],
            auth()->user()->fresh()->get('order_credits'),
            'The charge taken at submit time is returned when the video cannot be moderated'
        );
    }

    public function testAUserWhoWasNeverChargedIsNotGivenACredit(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        VideoReviewAgent::fake(fn () => throw new RuntimeException('Bedrock is down'));
        auth()->user()->set('order_credits', ['video' => ['fal-ai/another-model' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();

        $this->completeVideo($prompt, chargedModels: []);

        $this->assertSame('FAILED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(
            ['video' => ['fal-ai/another-model' => 1]],
            auth()->user()->fresh()->get('order_credits')
        );
    }

    public function testAVideoTheProviderFailedIsRefundedAndItsChatReplyShowsTheError(): void
    {
        $this->fakeProvider(['status' => 'FAILED', 'error' => ['message' => 'The provider is full']]);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();

        $this->checkStatus($prompt);

        $prompt->refresh();
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertSame('The provider is full', $prompt->message['video_error']);
        $this->assertTrue($response->fresh()->message['error'], 'A chat shows the error of its reply');
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
    }

    #[DataProvider('refusalsFromTheProvider')]
    public function testAVideoTheProviderRefusedIsRefundedAndItsOwnerIsTold(
        int $httpStatus,
        array $answer,
        string $reason
    ): void {
        Queue::fake();
        Http::fake(['*/api/v2/video/*' => Http::sequence()
            ->push(['status' => 'COMPLETED', 'request_id' => 'request-1'])
            ->push($answer, $httpStatus)]);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $prompt = $this->videoPromptWithoutReply();

        $this->checkStatus($prompt);

        $prompt->refresh();
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertSame($reason, $prompt->message['video_error']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
        $this->assertNull($this->nextCheck(), 'A refusal is final');
        Notification::assertSentToTimes($prompt->user, VideoProcessingPushNotification::class, 1);
    }

    /**
     * Answers production gave in Nov and Dec 2026, one for each shape.
     */
    public static function refusalsFromTheProvider(): array
    {
        $flagged = 'The content could not be processed because it contained material flagged by a content checker.';
        $refusal = ['type' => 'content_policy_violation', 'loc' => ['body', 'prompt'], 'msg' => $flagged];

        return [
            'a list of reasons' => [422, ['error' => true, 'detail' => [$refusal, $refusal]], $flagged],
            'a message and one reason' => [422, ['error' => true, 'message' => $flagged, 'detail' => $refusal], $flagged],
            'a text' => [
                400,
                ['error' => true, 'detail' => 'Generation failed: Input is sensitive'],
                'Generation failed: Input is sensitive',
            ],
            'a retired model' => [
                410,
                ['error' => true, 'detail' => 'This endpoint is deprecated and no longer available.'],
                'This endpoint is deprecated and no longer available.',
            ],
            'no reason at all' => [422, ['error' => true], 'Video processing failed on external service'],
        ];
    }

    #[DataProvider('passingProviderErrors')]
    public function testAFinishedVideoIsPublishedAfterTheProviderHadAPassingError(int $httpStatus): void
    {
        $prompt = $this->approvedVideoPrompt();
        Queue::fake();
        Http::fake(['*/api/v2/video/*' => Http::sequence()
            ->push(['status' => 'COMPLETED'])
            ->push('Service unavailable', $httpStatus)
            ->push(['status' => 'COMPLETED'])
            ->push(['data' => ['video' => ['url' => 'https://v3.fal.media/files/video.mp4']]])]);

        $this->checkStatus($prompt);
        $this->assertSame('IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
        ($this->nextCheck())();

        $this->assertSame('COMPLETED', $prompt->fresh()->message['video_processing_status']);
    }

    public static function passingProviderErrors(): array
    {
        return ['down' => [503], 'too many requests' => [429]];
    }

    public function testAVideoThatNeverFinishesIsCheckedAgainUntilItIsGivenUpAndRefunded(): void
    {
        Queue::fake();
        $this->fakeProvider(['status' => 'IN_PROGRESS']);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();

        $this->checkStatus($prompt);
        $retries = 0;

        while (($job = $this->nextCheck()) !== null && $retries < 50) {
            $this->assertSame('IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
            $job();
            $retries++;
        }

        $this->assertSame(15, $retries);
        $prompt->refresh();
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertSame('The video took too long to generate', $prompt->message['video_error']);
        $this->assertTrue($response->fresh()->message['error']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
        Notification::assertSentToTimes($prompt->user, VideoProcessingPushNotification::class, 1);
    }

    public function testAVideoThatFinishesAfterTheSecondCheckIsStillPublished(): void
    {
        $prompt = $this->approvedVideoPrompt();
        Queue::fake();
        $this->fakeProvider(
            ['status' => 'IN_PROGRESS'],
            ['status' => 'IN_PROGRESS'],
            ['status' => 'IN_PROGRESS'],
            ['status' => 'COMPLETED'],
            ['data' => ['video' => ['url' => 'https://v3.fal.media/files/video.mp4']]]
        );

        $this->checkStatus($prompt);

        while (($job = $this->nextCheck()) !== null) {
            $job();
        }

        $prompt->refresh();
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status'], json_encode($prompt->message));
        $this->assertSame(1, (int) $prompt->is_public);
    }

    public function testACheckThatBreaksDoesNotLeaveTheChatWaiting(): void
    {
        $this->fakeProvider(['status' => 'IN_PROGRESS']);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();
        $service = new class ($prompt, app(Apps::class)) extends VideoProcessingService {
            protected function scheduleVideoProcessingRetry(
                string $requestId,
                string $videoModel,
                array $params
            ): void {
                throw new RuntimeException('SECRET-QUEUE-HOST is down');
            }
        };

        $service->checkVideoProcessingStatus('request-1', 'veo3', $this->chargedParams());

        $prompt->refresh();
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertStringNotContainsString('SECRET-QUEUE-HOST', json_encode($prompt->message));
        $this->assertTrue($response->fresh()->message['error']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testAFailedDownloadLeavesNoFileBehind(): void
    {
        [$prompt] = $this->videoPromptWithResponse();
        SafeUrlFetcher::fake(fn (string $url): string => throw new RuntimeException('The video is gone'));
        $filesBefore = glob(sys_get_temp_dir() . '/video_*');

        $this->completeVideo($prompt);

        $this->assertSame('FAILED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame([], array_diff(glob(sys_get_temp_dir() . '/video_*'), $filesBefore));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAVideoTheAgentApprovesIsPublishedAndItsOwnerNotified(bool $isQueueDownAfterTheCommit): void
    {
        $prompt = $this->approvedVideoPrompt();
        $messagesBefore = $this->totalMessages();

        if ($isQueueDownAfterTheCommit) {
            Message::created(function (Message $nugget): void {
                $nugget->getConnection()->afterCommit(fn () => throw new RuntimeException('The queue is down'));
            });
        }

        $this->completeVideo($prompt);

        $prompt->refresh();
        $this->assertSame($messagesBefore + 1, $this->totalMessages());
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status'], json_encode($prompt->message));
        $this->assertSame(1, (int) $prompt->is_public);
        $this->assertNotEmpty($prompt->message['ai_video']);
        $this->assertSame('allowed', $prompt->get(CustomFieldEnum::VIDEO_REVIEW->value)['verdict']);
        // The job carries no templates, which used to crash the "video is ready" notification.
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
    }

    public function testOnlyAPictureThatWasCheckedBecomesTheThumbnail(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $prompt->addFileFromUrl('https://cdn.example.com/added-while-rendering.png', 'image');

        $this->completeVideo($prompt);

        $this->assertStringNotContainsString('added-while-rendering', $this->publishedThumbnail($prompt));
    }

    public function testACheckedInputPictureIsStillTheThumbnail(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $prompt->addFileFromUrl('https://cdn.example.com/added-while-rendering.png', 'image');
        $prompt->addFileFromUrl('https://cdn.example.com/checked-input.png', 'input');
        $checkedFile = $prompt->getFiles()->firstWhere('url', 'https://cdn.example.com/checked-input.png');

        $this->completeVideo($prompt, checkedFiles: [$checkedFile->filesystem_id]);

        $this->assertStringContainsString('checked-input.png', $this->publishedThumbnail($prompt));
    }

    public function testAPictureAttachedWhileTheVideoIsMadeIsNotPublishedWithIt(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $prompt->addFileFromUrl('https://cdn.example.com/checked-input.png', 'input');
        $checkedFileId = $prompt->getFiles()->sole()->filesystem_id;
        $prompt->addFileFromUrl('https://cdn.example.com/added-while-rendering.png', 'image');

        $this->completeVideo($prompt, checkedFiles: [$checkedFileId]);

        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        $this->assertSame(
            ['https://cdn.example.com/checked-input.png'],
            $prompt->fresh()->getFiles()->pluck('url')->all()
        );
    }

    public function testAJobThatDoesNotSayWhichFilesWereCheckedPublishesNone(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $prompt->addFileFromUrl('https://cdn.example.com/input.png', 'input');

        $this->completeVideo($prompt, checkedFiles: null);

        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        $this->assertCount(0, $prompt->fresh()->getFiles());
    }

    public function testAVideoIsPublishedAndAnnouncedWhenItsAuthorsMessagesCannotBeCounted(): void
    {
        $prompt = $this->approvedVideoPrompt();
        UsersAssociatedApps::updating(fn (UsersAssociatedApps $profile) => $profile->isDirty('total_messages_count')
            ? throw new RuntimeException('The database is down')
            : null);

        $this->completeVideo($prompt);

        $this->assertSame('COMPLETED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
    }

    public function testAVideoShorterThanTheThumbnailSecondIsPublishedWithAThumbnail(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $lastFileId = (int) Filesystem::max('id');
        $path = $this->makeVideo(seconds: 4);
        $video = (string) file_get_contents($path);
        @unlink($path);
        SafeUrlFetcher::fake(fn (string $url): string => $video);

        $this->completeVideo($prompt);

        $prompt->refresh();
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status'], json_encode($prompt->message));
        $thumbnail = Filesystem::where('id', '>', $lastFileId)->where('name', 'like', 'thumbnail_%')->first();
        $this->assertNotNull($thumbnail);
        $this->assertGreaterThan(0, (int) $thumbnail->size);
    }

    public function testAnApprovedVideoThatCannotBePublishedIsRefunded(): void
    {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $path = $this->makeVideo(seconds: 8);
        $downloads = [(string) file_get_contents($path)];
        @unlink($path);
        SafeUrlFetcher::fake(function (string $url) use (&$downloads): string {
            return array_shift($downloads) ?? throw new RuntimeException('The storage is down');
        });

        $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);

        $prompt->refresh();
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertSame(0, (int) $prompt->is_public);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
    }

    public function testAFailedSaveNeitherLosesNorRepeatsTheRefund(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        VideoReviewAgent::fake(fn () => throw new RuntimeException('Bedrock is down'));
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        Message::saving(fn (Message $message) => ($message->message['video_processing_status'] ?? null) === 'FAILED'
            ? throw new RuntimeException('The database is down')
            : null);

        try {
            $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);
            $this->fail('The failed save must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('The database is down', $e->getMessage());
        }

        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testAJobTheQueueRunsAgainDoesNotRefundTheSameVideoTwice(): void
    {
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full']);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        Message::saving(fn (Message $message) => ($message->message['video_processing_status'] ?? null) === 'FAILED'
            ? throw new RuntimeException('The database is down')
            : null);

        foreach (['first run', 'second run'] as $run) {
            try {
                $this->checkStatus($prompt->fresh());
                $this->fail("The {$run} must tell the queue that it failed");
            } catch (RuntimeException $e) {
                $this->assertSame('The database is down', $e->getMessage());
            }
        }

        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testTwoJobsThatFailAtTheSameTimeRefundTheVideoOnce(): void
    {
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'refused']);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        $otherJob = VideoProcessingService::claimLock($prompt, CustomFieldEnum::VIDEO_REFUNDED->value . '_request-1');
        $this->assertTrue($otherJob->get());

        try {
            $this->checkStatus($prompt);
        } finally {
            $otherJob->release();
        }

        $this->assertSame('FAILED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 1]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testTwoJobsThatFindTheSameVideoFinishedPublishItOnce(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $this->fakeProvider(...$this->finishedVideo());
        $otherJob = VideoProcessingService::claimLock(
            $prompt,
            IntegrationsEnum::PROMPT_MINE->value . '_video_processed_request-1'
        );
        $this->assertTrue($otherJob->get());

        try {
            $this->checkStatus($prompt);
        } finally {
            $otherJob->release();
        }

        VideoReviewAgent::assertNeverPrompted();
        $this->assertSame('IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
    }

    /**
     * @param array<int, string> $chargedModels
     */
    #[TestWith([['fal-ai/veo3'], 2])]
    #[TestWith([[], 1])]
    public function testAVideoThatWasWithheldIsNeverPublishedByALaterRun(array $chargedModels, int $creditsLeft): void
    {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full'], ...$this->finishedVideo());

        $this->checkStatus($prompt, chargedModels: $chargedModels);
        $this->checkStatus($prompt->fresh(), chargedModels: $chargedModels);

        VideoReviewAgent::assertNeverPrompted();
        $this->assertSame('FAILED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertSame(
            ['video' => ['fal-ai/veo3' => $creditsLeft]],
            auth()->user()->fresh()->get('order_credits')
        );
    }

    #[TestWith(['FAILED', 2])]
    #[TestWith(['BLOCKED', 1])]
    public function testADecisionThatCouldNotBeSavedIsCarriedOutByTheNextRun(string $status, int $creditsLeft): void
    {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        VideoReviewAgent::fake([$this->agentAnswer('reject', 'violence')])->preventStrayPrompts();
        $status === 'FAILED'
            ? $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full'], ...$this->finishedVideo())
            : $this->fakeProvider(...$this->finishedVideo());
        $isDown = true;
        Message::saving(function (Message $message) use (&$isDown, $status): void {
            if ($isDown && ($message->message['video_processing_status'] ?? null) === $status) {
                throw new RuntimeException('The database is down');
            }
        });

        try {
            $this->checkStatus($prompt);
            $this->fail('The first run must tell the queue that it failed');
        } catch (RuntimeException $e) {
            $this->assertSame('The database is down', $e->getMessage());
        }

        $isDown = false;
        $this->checkStatus($prompt->fresh());

        $this->assertSame($status, $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertTrue($prompt->children()->first()->message[$status === 'FAILED' ? 'error' : 'nsfw_flag']);
        $this->assertSame(
            ['video' => ['fal-ai/veo3' => $creditsLeft]],
            auth()->user()->fresh()->get('order_credits')
        );
    }

    public function testAFailedCheckLeavesAVideoThatAnotherJobIsPublishing(): void
    {
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        Http::fake(['*/api/v2/video/*' => function () use ($prompt) {
            $this->claimVideo($prompt->fresh(), now()->timestamp);

            return Http::response(['status' => 'FAILED', 'error' => 'The provider is full']);
        }]);

        $this->checkStatus($prompt);

        $this->assertSame('IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 1]], auth()->user()->fresh()->get('order_credits'));
    }

    #[TestWith([4000, 1])]
    #[TestWith([0, 1])]
    #[TestWith([null, 0])]
    public function testAVideoWhoseWorkerDiedIsRefundedOnlyWhenItsTimeIsOver(
        ?int $secondsSinceClaim,
        int $checksLeft
    ): void {
        Queue::fake();
        $this->freezeSecond();
        VideoReviewAgent::fake()->preventStrayPrompts();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();
        $this->fakeProvider(...$this->finishedVideo());
        // A version before this one saved `true`, which says nothing about when.
        $this->claimVideo($prompt, $secondsSinceClaim === null ? true : now()->timestamp);

        $this->checkStatus($prompt);

        Queue::assertPushed(CallQueuedClosure::class, $checksLeft);

        if ($secondsSinceClaim !== null) {
            $this->assertSame('IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
            $this->travel($secondsSinceClaim)->seconds();
            ($this->nextCheck())();
        }

        $isOver = $secondsSinceClaim !== 0;
        $this->assertSame($isOver ? 'FAILED' : 'IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame($isOver, $response->fresh()->message['error'] ?? false);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertSame(
            ['video' => ['fal-ai/veo3' => $isOver ? 2 : 1]],
            auth()->user()->fresh()->get('order_credits')
        );
        VideoReviewAgent::assertNeverPrompted();
    }

    public function testAVideoWhoseClaimCouldNotBeSavedIsRefunded(): void
    {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $this->fakeProvider(...$this->finishedVideo());
        $hasFailed = false;
        AppsCustomFields::saving(function (AppsCustomFields $field) use (&$hasFailed): void {
            if (! $hasFailed && str_contains($field->name, '_video_processed_')) {
                $hasFailed = true;

                throw new RuntimeException('The database is down');
            }
        });

        $this->checkStatus($prompt);

        $this->assertTrue($hasFailed);
        $this->assertSame('FAILED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testARunAfterTheDecisionWasCarriedOutDoesNotTellTheOwnerAgain(): void
    {
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full']);

        $this->checkStatus($prompt);
        $this->checkStatus($prompt->fresh());

        Notification::assertSentToTimes($prompt->user, VideoProcessingPushNotification::class, 1);
    }

    public function testAnOwnerWhoCouldNotBeToldIsToldByALaterRun(): void
    {
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full']);
        $notifications = new class () extends NotificationFake {
            public bool $isDown = true;

            public function send($notifiables, $notification): void
            {
                $this->isDown ? throw new RuntimeException('The queue is down') : parent::send($notifiables, $notification);
            }
        };
        Notification::swap($notifications);

        $this->checkStatus($prompt);
        $notifications->isDown = false;
        $this->checkStatus($prompt->fresh());
        $this->checkStatus($prompt->fresh());

        Notification::assertSentToTimes($prompt->user, VideoProcessingPushNotification::class, 1);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testTwoJobsThatCarryOutTheSameDecisionTellTheOwnerOnce(): void
    {
        [$prompt] = $this->videoPromptWithResponse();
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full']);
        $notifications = new class () extends NotificationFake {
            public ?Closure $otherJob = null;

            public function send($notifiables, $notification): void
            {
                $otherJob = $this->otherJob;
                $this->otherJob = null;
                $otherJob?->__invoke();
                parent::send($notifiables, $notification);
            }
        };
        Notification::swap($notifications);
        $notifications->otherJob = fn () => $this->checkStatus($prompt->fresh());

        $this->checkStatus($prompt);

        $this->assertNull($notifications->otherJob);
        Notification::assertSentToTimes($prompt->user, VideoProcessingPushNotification::class, 1);
    }

    #[TestWith([true, 1])]
    #[TestWith([false, 2])]
    public function testTheVideoOfADeletedPostIsNotPublishedAndIsRefundedOnlyWhenItFailed(
        bool $isFinished,
        int $creditsLeft
    ): void {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $this->fakeProvider(...($isFinished ? $this->finishedVideo() : [['status' => 'FAILED', 'error' => 'Full']]));
        $prompt->softDelete();
        $replies = $prompt->children()->count();

        $this->checkStatus($prompt);

        VideoReviewAgent::assertNeverPrompted();
        $this->assertSame($replies, $prompt->children()->count());
        $this->assertSame(0, (int) $prompt->is_public);
        $this->assertSame(['video' => ['fal-ai/veo3' => $creditsLeft]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testAProviderThatIsDownDoesNotDiscardTheVideo(): void
    {
        $prompt = $this->approvedVideoPrompt();
        Queue::fake();
        Sleep::fake();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        Http::fake(['*/api/v2/video/*' => Http::sequence()
            ->pushFailedConnection()
            ->pushFailedConnection()
            ->pushFailedConnection()
            ->pushFailedConnection()
            ->pushFailedConnection()
            ->push(['status' => 'COMPLETED'])
            ->push(['data' => ['video' => ['url' => 'https://v3.fal.media/files/video.mp4']]])]);

        $this->checkStatus($prompt);
        $this->assertSame('IN_QUEUE', $prompt->fresh()->message['video_processing_status']);
        ($this->nextCheck())();

        $this->assertSame('COMPLETED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 1]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testAPublishedVideoGetsItsTypeWhenItCannotReachTheFollowers(): void
    {
        $prompt = $this->approvedVideoPrompt();
        TagEntity::creating(fn () => throw new RuntimeException('The database is down'));

        $this->completeVideo($prompt);

        $prompt = $prompt->fresh();
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status']);
        $this->assertSame('prompt', $prompt->messageType->verb);
    }

    public function testASecondRequestForTheSamePromptIsRefundedToo(): void
    {
        $this->fakeProvider(['status' => 'FAILED', 'error' => 'The provider is full']);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();

        $this->checkStatus($prompt, 'request-1');
        $this->checkStatus($prompt->fresh(), 'request-2');

        $this->assertSame(['video' => ['fal-ai/veo3' => 3]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testABlockedVideoStaysBlockedAndPaidForWhenItsReviewCannotBeSaved(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        VideoReviewAgent::fake([$this->agentAnswer('reject', 'violence')])->preventStrayPrompts();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt] = $this->videoPromptWithResponse();
        AppsCustomFields::saving(fn (AppsCustomFields $field) => $field->name === CustomFieldEnum::VIDEO_REVIEW->value
            ? throw new RuntimeException('The database is down')
            : null);

        $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);

        $this->assertSame('BLOCKED', $prompt->fresh()->message['video_processing_status']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 1]], auth()->user()->fresh()->get('order_credits'));
    }

    #[TestWith(['saving'])]
    #[TestWith(['creating'])]
    public function testAVideoThatCannotBePublishedLeavesNoPublicCopyBehind(string $brokenStep): void
    {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $brokenStep === 'creating'
            ? Message::creating(fn () => throw new RuntimeException('The database is down'))
            : Message::updating(fn (Message $message) => ($message->message['video_processing_status'] ?? null) === 'COMPLETED'
                ? throw new RuntimeException('The database is down')
                : null);

        $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);

        $prompt->refresh();
        $this->assertSame('FAILED', $prompt->message['video_processing_status']);
        $this->assertArrayNotHasKey('ai_video', $prompt->message);
        $this->assertSame(0, (int) $prompt->is_public);
        $this->assertSame(1, $prompt->children()->count(), 'Only the chat reply that was already there');
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testANuggetThatWasRolledBackIsNeverIndexed(): void
    {
        $prompt = $this->approvedVideoPrompt();
        $messagesBefore = $this->totalMessages();
        Queue::fake([TenantAwareMakeSearchable::class]);
        $nuggetId = null;
        Message::saved(function (Message $message) use (&$nuggetId): void {
            if ($message->wasRecentlyCreated && $message->parent_id !== null) {
                $nuggetId = $message->getId();

                throw new RuntimeException('The database is down');
            }
        });

        $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);

        $this->assertNull(Message::withoutGlobalScopes()->find($nuggetId));
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $jobs = Queue::pushed(
            TenantAwareMakeSearchable::class,
            fn (TenantAwareMakeSearchable $job): bool => $job->models->contains($nuggetId)
        );
        $this->assertNotEmpty($jobs);
        $jobs->each(fn (TenantAwareMakeSearchable $job) => $this->assertEmpty(
            unserialize(serialize($job))->models,
            'The worker reads the rows again, and this one was rolled back'
        ));
        $this->assertSame($messagesBefore, $this->totalMessages(), 'A message that was rolled back is not counted');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAPublishedVideoIsNotRefundedWhenItsStateCannotBeRead(bool $isQueueDown): void
    {
        $prompt = $this->approvedVideoPrompt();
        $this->fakeProvider(...$this->finishedVideo());
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        $connection = $prompt->getConnection();
        $level = $connection->transactionLevel();
        $isDown = false;
        Event::listen(function (TransactionCommitted $event) use ($connection, $level, &$isDown): void {
            $isDown = $isDown || ($event->connection === $connection && $connection->transactionLevel() === $level);
        });
        Message::retrieved(function () use (&$isDown): void {
            if ($isDown) {
                throw new RuntimeException('The database is down');
            }
        });
        MessageType::fromApp(app(Apps::class))->where('verb', 'prompt')->update(['verb' => 'prompt-renamed']);
        $service = new class ($prompt, app(Apps::class), ['is_queue_down' => $isQueueDown]) extends VideoProcessingService {
            public int $checksLeft = 0;

            protected function scheduleCheckAfterClaim(int $claimedAt, string $videoModel, array $params): void
            {
                $this->config['is_queue_down'] ? throw new RuntimeException('The queue is down') : $this->checksLeft++;
            }
        };
        $failure = null;

        try {
            $service->checkVideoProcessingStatus('request-1', 'veo3', $this->chargedParams());
        } catch (RuntimeException $e) {
            $failure = $e->getMessage();
        }

        $this->assertTrue($isDown);
        // Nobody knows yet whether it is out, so another job has to look again, or the queue repeats this one.
        $this->assertSame($isQueueDown ? 0 : 1, $service->checksLeft);
        $this->assertSame($isQueueDown ? 'The queue is down' : null, $failure);
        $isDown = false;
        $prompt = $prompt->fresh();
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status']);
        $this->assertSame(1, (int) $prompt->is_public);
        $this->assertSame(['video' => ['fal-ai/veo3' => 1]], auth()->user()->fresh()->get('order_credits'));
    }

    public function testAVideoThatIsAlreadyPublishedIsNotRefundedWhenALaterStepFails(): void
    {
        $prompt = $this->approvedVideoPrompt();
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        MessageType::fromApp(app(Apps::class))->where('verb', 'prompt')->update(['verb' => 'prompt-renamed']);

        $this->completeVideo($prompt, chargedModels: ['fal-ai/veo3']);

        $prompt->refresh();
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status']);
        $this->assertSame(1, (int) $prompt->is_public);
        $this->assertSame(['video' => ['fal-ai/veo3' => 1]], auth()->user()->fresh()->get('order_credits'));
    }

    /**
     * @param array<string, mixed> ...$answers one per request, the last one repeated
     */
    private function fakeProvider(array ...$answers): void
    {
        Http::fake(['*/api/v2/video/*' => function () use (&$answers) {
            return Http::response(count($answers) > 1 ? array_shift($answers) : $answers[0]);
        }]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function finishedVideo(): array
    {
        return [
            ['status' => 'COMPLETED'],
            ['data' => ['video' => ['url' => 'https://v3.fal.media/files/video.mp4']]],
        ];
    }

    /**
     * @param array<int, string> $chargedModels
     */
    private function checkStatus(
        Message $prompt,
        string $requestId = 'request-1',
        array $chargedModels = ['fal-ai/veo3']
    ): void {
        new VideoProcessingService($prompt, app(Apps::class))->checkVideoProcessingStatus(
            $requestId,
            'veo3',
            [VideoProcessingService::CHARGED_MODELS => $chargedModels]
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function chargedParams(): array
    {
        return [VideoProcessingService::CHARGED_MODELS => ['fal-ai/veo3']];
    }

    private function claimVideo(Message $prompt, int|bool $claimedAt): void
    {
        $prompt->set(IntegrationsEnum::PROMPT_MINE->value . '_video_processed_request-1', $claimedAt);
    }

    private function nextCheck(): ?Closure
    {
        $job = Queue::pushed(CallQueuedClosure::class)->first();
        Queue::fake();

        return $job?->closure->getClosure();
    }

    private function approvedVideoPrompt(): Message
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        VideoReviewAgent::fake([$this->agentAnswer('approve', 'none')])->preventStrayPrompts();
        config(['filesystems.disks.s3' => [
            ...config('filesystems.disks.s3'),
            'key' => 'test', 'secret' => 'test', 'region' => 'us-east-1', 'bucket' => 'test',
        ]]);
        $disk = Storage::fake('s3');
        // An app with its own bucket builds its disk on demand, and only the driver is common to both.
        Storage::extend('s3', fn () => $disk);
        Storage::extend('gcs', fn () => $disk);
        $this->ensureMessageTypes(['memo', 'prompt']);
        [$prompt] = $this->videoPromptWithResponse(['title' => 'A giraffe in the city']);

        return $prompt;
    }

    /**
     * @return array{Message, Message}
     */
    private function videoPromptWithResponse(array $message = []): array
    {
        $prompt = $this->createPromptMessage([
            'prompt' => 'make it more steamy',
            'type' => 'video-format',
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/veo3', 'name' => 'Veo 3'],
            'video_processing_status' => 'IN_QUEUE',
            ...$message,
        ], isPublic: 0);
        $response = $this->createPromptMessage(
            ['video' => '', 'nsfw_flag' => false],
            isPublic: 1,
            parentId: $prompt->getId()
        );

        return [$prompt, $response];
    }

    /**
     * What the composer sends: the reply is only created when the video is published.
     */
    private function videoPromptWithoutReply(): Message
    {
        [$prompt, $response] = $this->videoPromptWithResponse();
        $response->forceDelete();

        return $prompt;
    }

    /**
     * A published video becomes a prompt and gets a memo nugget, so the app needs both types.
     */
    private function ensureMessageTypes(array $verbs): void
    {
        $app = app(Apps::class);

        foreach ($verbs as $verb) {
            if (! MessageType::fromApp($app)->where('verb', $verb)->exists()) {
                MessageType::factory()->create(['apps_id' => $app->getId(), 'verb' => $verb, 'name' => $verb]);
            }
        }
    }

    private function totalMessages(): int
    {
        return (int) auth()->user()->getAppProfile(app(Apps::class))->fresh()->total_messages_count;
    }

    private function publishedThumbnail(Message $prompt): string
    {
        $this->assertSame('COMPLETED', $prompt->fresh()->message['video_processing_status']);

        return $prompt->children()->get()->pluck('message.thumbnail')->filter()->sole();
    }

    /**
     * @param array<int, string> $chargedModels
     * @param array<int, int>|null $checkedFiles null for a job that does not say which files were checked
     */
    private function completeVideo(Message $prompt, array $chargedModels = [], ?array $checkedFiles = []): void
    {
        $service = new class ($prompt, app(Apps::class)) extends VideoProcessingService {
            public function complete(string $videoUrl, array $params): void
            {
                $this->processCompletedVideo($videoUrl, 'request-1', $params);
            }
        };

        $service->complete('https://v3.fal.media/files/video.mp4', [
            VideoProcessingService::CHARGED_MODELS => $chargedModels,
            VideoProcessingService::REQUEST_ID => 'request-1',
            ...($checkedFiles === null ? [] : [VideoProcessingService::CHECKED_FILES => $checkedFiles]),
        ]);
    }

    private function agentAnswer(string $decision, string $category): array
    {
        return ['shows' => 'A test pattern.', 'category' => $category, 'decision' => $decision, 'reason' => 'Test.'];
    }

    private function moderationResult(bool $sexual): array
    {
        return ['results' => [[
            'flagged' => $sexual,
            'categories' => ['sexual' => $sexual, 'sexual/minors' => false],
            'category_scores' => ['sexual' => $sexual ? 0.95 : 0.01, 'sexual/minors' => 0.0],
        ]]];
    }
}
