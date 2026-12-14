<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Notifications\VideoProcessingPushNotification;
use Kanvas\Connectors\PromptMine\Services\VideoProcessingService;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use PHPUnit\Framework\Attributes\Group;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\TestCase;

#[Group('serial')]
final class VideoProcessingModerationTest extends TestCase
{
    use CreatesPromptMessages;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'social'];

    private const string ENDPOINT = 'https://api.openai.com/v1/moderations';

    private mixed $previousOrderCredits = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousOrderCredits = auth()->user()->get('order_credits');
        config(['ai.providers.openai.key' => 'test-openai-key']);
        Notification::fake();
        Http::preventStrayRequests();
        $video = $this->makeVideoBytes();
        SafeUrlFetcher::fake(fn (string $url): string => $video);
    }

    protected function tearDown(): void
    {
        $user = auth()->user();
        $this->previousOrderCredits === null
            ? $user->del('order_credits')
            : $user->set('order_credits', $this->previousOrderCredits);

        parent::tearDown();
    }

    public function testAnExplicitVideoIsNeitherPublishedNorStored(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: true))]);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();

        $this->completeVideo($prompt);

        $prompt->refresh();
        $this->assertSame(0, (int) $prompt->is_public);
        $this->assertSame('BLOCKED', $prompt->message['video_processing_status']);
        $this->assertTrue($prompt->message['nsfw_flag']);
        $this->assertArrayNotHasKey('ai_video', $prompt->message);
        $this->assertTrue($response->fresh()->message['nsfw_flag']);
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 1]],
            auth()->user()->fresh()->get('order_credits'),
            'A blocked video keeps its charge'
        );
    }

    public function testAVideoThatCouldNotBeModeratedIsFailedNotPublished(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['error' => 'down'], 500)]);
        auth()->user()->set('order_credits', ['video' => ['fal-ai/veo3' => 1]]);
        [$prompt, $response] = $this->videoPromptWithResponse();

        $this->completeVideo($prompt);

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

    public function testACleanVideoIsPublishedAndItsOwnerNotified(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->moderationResult(sexual: false))]);
        config(['filesystems.disks.s3' => [
            ...config('filesystems.disks.s3'),
            'key' => 'test', 'secret' => 'test', 'region' => 'us-east-1', 'bucket' => 'test',
        ]]);
        Storage::fake('s3');
        $this->ensureMessageTypes(['memo', 'prompt']);
        [$prompt] = $this->videoPromptWithResponse(['title' => 'A giraffe in the city']);

        $this->completeVideo($prompt);

        $prompt->refresh();
        $this->assertSame('COMPLETED', $prompt->message['video_processing_status'], json_encode($prompt->message));
        $this->assertSame(1, (int) $prompt->is_public);
        $this->assertNotEmpty($prompt->message['ai_video']);
        // The job carries no templates, which used to crash the "video is ready" notification.
        Notification::assertSentTo($prompt->user, VideoProcessingPushNotification::class);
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

    private function completeVideo(Message $prompt): void
    {
        $service = new class ($prompt, app(Apps::class)) extends VideoProcessingService {
            public function complete(string $videoUrl): void
            {
                $this->processCompletedVideo($videoUrl, 'request-1', []);
            }
        };

        $service->complete('https://v3.fal.media/files/video.mp4');
    }

    private function moderationResult(bool $sexual): array
    {
        return ['results' => [[
            'flagged' => $sexual,
            'categories' => ['sexual' => $sexual, 'sexual/minors' => false],
            'category_scores' => ['sexual' => $sexual ? 0.95 : 0.01, 'sexual/minors' => 0.0],
        ]]];
    }

    private function makeVideoBytes(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'moderation_video_') . '.mp4';
        exec(
            'ffmpeg -loglevel error -y -f lavfi -i testsrc=duration=8:size=160x120:rate=5 -pix_fmt yuv420p '
            . escapeshellarg($path),
            result_code: $exitCode
        );
        $this->assertSame(0, $exitCode, 'ffmpeg must be available to build the test video');
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }
}
