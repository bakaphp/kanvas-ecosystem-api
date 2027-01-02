<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Baka\Contracts\AppInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\PromptMine\Client as PromptClient;
use Kanvas\Connectors\PromptMine\Enums\ConfigurationEnum;
use Kanvas\Connectors\PromptMine\Handlers\PromptMineHandler;
use Kanvas\Connectors\PromptMine\Services\VideoCreationService;
use Kanvas\Connectors\PromptMine\Services\VideoProcessingService;
use Kanvas\Connectors\PromptMine\Workflows\Activities\LLMMessageResponseActivity;
use Kanvas\Connectors\PromptMine\Workflows\Activities\PromptVideoFilterActivity;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Users\Events\UpdateUserProfileEvent;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Laravel\Ai\AnonymousAgent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionFunction;
use RuntimeException;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;
use Throwable;

#[Group('serial')]
final class LLMMessageResponseActivityModerationTest extends TestCase
{
    use CreatesPromptMessages;
    use DatabaseTransactions;
    use HasIntegrationCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'social', 'workflow'];

    private const string VIDEO_API_URL = 'https://video-proxy.test';
    private const string IMAGE_API_URL = 'https://image-proxy.test/api/image/fal-ai/image-to-image';
    private const string IMAGE_OPENAI_API_URL = 'https://image-proxy.test/openai';
    private const string NSFW_IMAGE_URL = 'https://cdn.example.com/nsfw.png';
    private const string MODERATION_ENDPOINT = 'https://api.openai.com/v1/moderations';

    /**
     * @var array<string, mixed>
     */
    private array $previousSettings = [];
    private mixed $previousOrderCredits = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);
        $settings = [
            'PROMPT_VIDEO_API_URL' => self::VIDEO_API_URL,
            ConfigurationEnum::BASE_URL->value => self::VIDEO_API_URL,
            'PROMPT_VIDEO_WAIT_TIME' => 0,
            'PROMPT_IMAGE_API_URL' => self::IMAGE_API_URL,
            'PROMPT_IMAGE_API_URL_OPENAI' => self::IMAGE_OPENAI_API_URL,
            'NSFW_IMAGE_URL' => self::NSFW_IMAGE_URL,
        ];

        foreach ($settings as $key => $value) {
            $this->previousSettings[$key] = $app->get($key);
            $app->set($key, $value);
        }

        $globalCompanyKey = AppSettingsEnums::GLOBAL_USER_REGISTRATION_ASSIGN_GLOBAL_COMPANY->getValue();
        $this->previousSettings[$globalCompanyKey] = $app->get($globalCompanyKey);
        $app->del($globalCompanyKey);

        $this->previousOrderCredits = auth()->user()->get('order_credits');
        config(['ai.providers.openai.key' => 'test-openai-key']);
        Notification::fake();
        AnonymousAgent::fake(array_fill(0, 10, 'A generated title'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $app = app(Apps::class);

        foreach ($this->previousSettings as $key => $value) {
            $value === null ? $app->del($key) : $app->set($key, $value);
        }

        $user = auth()->user();
        $this->previousOrderCredits === null
            ? $user->del('order_credits')
            : $user->set('order_credits', $this->previousOrderCredits);

        parent::tearDown();
    }

    public function testAnExplicitVideoPromptIsBlockedBeforeAnythingIsGeneratedOrCharged(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: true)]);
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('show the woman with nothing on'), isPublic: 1);

        $result = $this->runActivity($prompt);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        Http::assertSentCount(1);

        $prompt->refresh();
        $this->assertSame(0, (int) $prompt->is_public, 'A blocked prompt must never reach the public feed');
        $this->assertTrue($prompt->message['nsfw_flag']);

        $response = $prompt->children()->first();
        $this->assertNotNull($response, 'The app needs a response message to show its blocked-chat notice');
        $this->assertTrue($response->message['nsfw_flag']);
        $this->assertSame('Content Warning', $response->message['title']);

        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 2]],
            $this->credits(),
            'Nothing was charged, so a blocked prompt must not refund a credit either'
        );
    }

    public function testASubmittedVideoIsProcessingAndKeepsItsCharge(): void
    {
        Queue::fake();
        $this->fakeModeration([$this->moderationResult(sexual: false)], [
            self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1']),
        ]);
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('a giraffe walking through a city'), isPublic: 1);

        $result = $this->runActivity($prompt);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertTrue($result['result'], 'A video that is still rendering is not an error');
        Queue::assertPushed(
            CallQueuedClosure::class,
            fn (CallQueuedClosure $job): bool => ['fal-ai/veo3'] === new ReflectionFunction($job->closure->getClosure())
                ->getStaticVariables()['params'][VideoProcessingService::CHARGED_MODELS]
        );

        $prompt->refresh();
        $this->assertSame('video-request-1', $prompt->message['video_request_id']);
        $this->assertSame(0, (int) $prompt->is_public, 'The video only goes public after its frames are moderated');
        $this->assertFalse($prompt->children()->first()->message['error']);

        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 1]],
            $this->credits(),
            'The first video in a chat must be charged like any other'
        );
    }

    public function testAFailedVideoSubmitIsRefundedExactlyOnce(): void
    {
        Queue::fake();
        $this->fakeModeration([$this->moderationResult(sexual: false)], [
            self::VIDEO_API_URL . '/*' => Http::response(['error' => 'provider unavailable'], 503),
        ]);
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('a giraffe walking through a city'), isPublic: 1);

        $result = $this->runActivity($prompt);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        Queue::assertNotPushed(CallQueuedClosure::class);

        $response = $prompt->fresh()->children()->first();
        $this->assertNotNull($response, 'A failed submit still answers the chat, so it is never left waiting');
        $this->assertTrue($response->message['error']);

        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 2]],
            $this->credits(),
            'The charge is returned once, not once per layer that saw the failure'
        );
    }

    #[TestWith([true, ['fal-ai/veo3' => 2], ['fal-ai/veo3' => 1]])]
    #[TestWith([true, ['fal-ai/another-model' => 1], ['fal-ai/another-model' => 1]])]
    #[TestWith([false, ['fal-ai/veo3' => 2], ['fal-ai/veo3' => 1]])]
    #[TestWith([false, ['fal-ai/another-model' => 1], ['fal-ai/another-model' => 1]])]
    public function testAVideoWhoseCheckCannotBeScheduledIsRefundedAndTheNextRunSendsItAgain(
        bool $isWorkflow,
        array $videoCredits,
        array $creditsAfterTheNextRun
    ): void {
        Queue::fake();
        $this->fakeModeration(array_fill(0, 2, $this->moderationResult(sexual: false)), [
            self::VIDEO_API_URL . '/*' => Http::sequence()
                ->push(['request_id' => 'video-request-1'])
                ->push(['request_id' => 'video-request-2']),
        ]);
        $this->setCredits(['video' => $videoCredits]);
        $prompt = $this->createPromptMessage($this->videoPrompt('a giraffe walking through a city'), isPublic: 1);

        $result = $this->sendVideo($prompt, $isWorkflow, isQueueDown: true);

        $this->assertFalse($result['result'] ?? null, json_encode($result));
        $this->assertStringContainsString('The queue is down', $result['message']);
        $this->assertSame(['video' => $videoCredits], $this->credits());

        $result = $this->sendVideo($prompt->fresh(), $isWorkflow);

        $this->assertTrue($result['result'] ?? null, json_encode($result));
        $this->assertSame('video-request-2', $prompt->fresh()->message['video_request_id']);
        $this->assertCount(1, Queue::pushed(CallQueuedClosure::class));
        $this->assertSame(['video' => $creditsAfterTheNextRun], $this->credits());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testARepeatedRunNeitherSendsNorChargesTheVideoAgain(bool $isWorkflow): void
    {
        Queue::fake();
        $this->fakeModeration(array_fill(0, 2, $this->moderationResult(sexual: false)), [
            self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1']),
        ]);
        $this->setCredits(['video' => ['fal-ai/veo3' => 3]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('a giraffe walking through a city'), isPublic: 1);

        $this->sendVideo($prompt, $isWorkflow);
        $result = $this->sendVideo($prompt->fresh(), $isWorkflow);

        $this->assertTrue($result['result'] ?? null, json_encode($result));
        $this->assertSame('video-request-1', $result['request_id']);
        $this->assertCount(1, Http::recorded($this->isSentToTheVideoProvider(...)));
        $this->assertCount(1, Queue::pushed(CallQueuedClosure::class));
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], $this->credits());
    }

    #[TestWith([true, true])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function testAPromptChangedAfterItsCheckIsNotSent(bool $isWorkflow, bool $hasPicture): void
    {
        Queue::fake();
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage([
            ...$this->videoPrompt('a giraffe walking through a city'),
            'hasFiles' => $hasPicture,
        ], isPublic: 1);
        $prompt->addFileFromUrl('https://cdn.example.com/checked.png', 'image');
        Http::fake([
            self::MODERATION_ENDPOINT => function (Request $request) use ($prompt) {
                if (is_string($request['input'])) {
                    $stored = $prompt->fresh();
                    $stored->message = [...$stored->message, 'prompt' => 'an explicit request'];
                    $stored->saveQuietly();
                }

                return Http::response(['results' => [$this->moderationResult(sexual: false)]]);
            },
            self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1']),
        ]);

        $isWorkflow ? $this->sendVideo($prompt, isWorkflow: true) : $this->runActivity($prompt);

        $sent = Http::recorded($this->isSentToTheVideoProvider(...))->sole()[0];
        $this->assertSame('a giraffe walking through a city', $sent['prompt']);
    }

    public function testTheVideoWorkflowStopsABlockedPromptBeforeItIsCharged(): void
    {
        Queue::fake();
        $this->fakeModeration(
            [$this->moderationResult(sexual: true)],
            [self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1'])]
        );
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('an explicit request'), isPublic: 1);

        $result = $this->sendVideo($prompt, isWorkflow: true);

        $this->assertFalse($result['result'] ?? null, json_encode($result));
        $this->assertStringContainsString('Prompt flagged as NSFW', $result['message']);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], $this->credits());
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::VIDEO_API_URL));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPictureSwappedDuringItsCheckIsNeitherSentNorTrusted(bool $isWorkflow): void
    {
        Queue::fake();
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage([
            ...$this->videoPrompt('animate this picture'),
            'hasFiles' => true,
        ], isPublic: 1);
        $prompt->addFileFromUrl('https://cdn.example.com/checked.png', 'image');
        $checkedFile = $prompt->getFiles()->first();
        Http::fake([
            self::MODERATION_ENDPOINT => function (Request $request) use ($prompt) {
                if (! is_string($request['input'])) {
                    $prompt->deleteFiles();
                    $prompt->addFileFromUrl('https://cdn.example.com/swapped.png', 'other');
                }

                return Http::response(['results' => [$this->moderationResult(sexual: false)]]);
            },
            self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1']),
        ]);

        $result = $this->sendVideo($prompt, $isWorkflow);

        $this->assertTrue($result['result'] ?? null, json_encode($result));
        $this->assertSame('https://cdn.example.com/swapped.png', $prompt->getFiles()->first()->url);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::VIDEO_API_URL)
            && $request['image_url'] === 'https://cdn.example.com/checked.png');
        $job = Queue::pushed(CallQueuedClosure::class)->sole();
        $params = new ReflectionFunction($job->closure->getClosure())->getStaticVariables()['params'];
        $this->assertSame([$checkedFile->filesystem_id], $params[VideoProcessingService::CHECKED_FILES]);
    }

    public function testABlockedInputImageNeverMintsAVideoCredit(): void
    {
        Queue::fake();
        $this->fakeModeration([
            $this->moderationResult(sexual: false),
            $this->moderationResult(sexual: true),
        ]);
        $this->setCredits(['video' => ['fal-ai/another-model' => 1]]);
        $prompt = $this->createPromptMessage([
            ...$this->videoPrompt('animate this picture'),
            'hasFiles' => true,
        ], isPublic: 1);
        $prompt->addFileFromUrl('https://cdn.example.com/explicit-input.png', 'image');

        $result = $this->runActivity($prompt);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        Queue::assertNotPushed(CallQueuedClosure::class);
        $this->assertSame(
            ['video' => ['fal-ai/another-model' => 1]],
            $this->credits(),
            'A user with no veo3 credit was never charged, so the failed submit must not refund one'
        );
    }

    public function testAVideoWhoseInputImageCouldNotBeCheckedIsNotCreatedAndIsRefunded(): void
    {
        Queue::fake();
        $this->fakeModeration(
            [$this->moderationResult(sexual: false)],
            [self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1'])],
            unavailableAfter: true
        );
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage([
            ...$this->videoPrompt('animate this picture'),
            'hasFiles' => true,
        ], isPublic: 1);
        $prompt->addFileFromUrl('https://cdn.example.com/unchecked-input.png', 'image');

        $result = $this->runActivity($prompt);

        $this->assertFalse($result['result'] ?? null, json_encode($result));
        Queue::assertNotPushed(CallQueuedClosure::class);
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::VIDEO_API_URL));
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertArrayNotHasKey('nsfw_flag', $prompt->fresh()->message);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], $this->credits());
    }

    public function testAFilterWhoseInputImageCouldNotBeCheckedIsNeitherRunNorCharged(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)], unavailableAfter: true);
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->runActivity($prompt);

        $this->assertFalse($result['result'] ?? null, json_encode($result));
        Http::assertNotSent(fn (Request $request): bool => $request->url() === self::IMAGE_OPENAI_API_URL);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertStringContainsString(
            'moderation is unavailable',
            $prompt->children()->first()->message['error_reason']
        );
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
    }

    public function testAnExplicitTextReplyIsReplacedAndNeverKeptInTheStoredChatHistory(): void
    {
        $this->fakeModeration([
            $this->moderationResult(sexual: false),
            $this->moderationResult(sexual: true),
        ]);
        $prompt = $this->createPromptMessage([
            'prompt' => 'tell me a story',
            'ai_model' => ['key' => 'gemini', 'value' => 'gemini-2.5-flash', 'name' => 'Gemini'],
        ], isPublic: 1);

        $result = $this->runActivity($prompt, $this->promptClient(chat: ['responseText' => 'EXPLICIT-REPLY-TEXT']));

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        $this->assertStringNotContainsString('EXPLICIT-REPLY-TEXT', json_encode($result['chat_history']));
        $this->assertSame(0, (int) $prompt->fresh()->is_public);

        $response = $prompt->children()->first();
        $this->assertNotNull($response);
        $this->assertTrue($response->message['nsfw_flag']);
        $this->assertStringNotContainsString('EXPLICIT-REPLY-TEXT', json_encode($response->message));
        $this->assertNotEmpty($response->message['chat_history'], 'The conversation keeps its shape');
        $history = $response->message['chat_history'];
        $this->assertSame('assistant', end($history)['role']);
    }

    public function testAnExplicitGeneratedImageIsReplacedAndNeverKeptInTheStoredChatHistory(): void
    {
        $this->fakeModeration([
            $this->moderationResult(sexual: false),
            $this->moderationResult(sexual: true),
        ]);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/explicit.png']]);
        $result = $this->runActivity($prompt, $client);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);

        $response = $prompt->children()->first();
        $this->assertNotNull($response);
        $this->assertTrue($response->message['nsfw_flag']);
        $this->assertSame(self::NSFW_IMAGE_URL, $response->message['image']);
        $this->assertStringNotContainsString('explicit.png', json_encode($response->message['chat_history']));
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits());
    }

    public function testABlockedGeneratedImageNeverMintsACreditForAUserWithNone(): void
    {
        $this->fakeModeration([
            $this->moderationResult(sexual: false),
            $this->moderationResult(sexual: true),
        ]);
        $this->setCredits(['image' => ['fal-ai/another-model' => 1]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/explicit.png']]);
        $result = $this->runActivity($prompt, $client);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        $this->assertSame(
            ['image' => ['fal-ai/another-model' => 1]],
            $this->credits(),
            'A user with no flux credit was never charged, so a blocked image must not refund one'
        );
    }

    public function testAGeneratedImageThatCouldNotBeCheckedNeverMintsACreditForAUserWithNone(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)], unavailableAfter: true);
        $this->setCredits(['image' => ['fal-ai/another-model' => 1]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/unchecked.png']]);
        $result = $this->runActivity($prompt, $client);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        $this->assertSame(
            ['image' => ['fal-ai/another-model' => 1]],
            $this->credits(),
            'A user with no flux credit was never charged, so an unchecked image must not refund one'
        );
    }

    public function testAGeneratedImageThatCouldNotBeCheckedIsNotPublishedAndIsRefunded(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)], unavailableAfter: true);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/unchecked.png']]);
        $result = $this->runActivity($prompt, $client);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);

        $response = $prompt->children()->first();
        $this->assertNotNull($response);
        $this->assertTrue($response->message['error']);
        $this->assertStringNotContainsString('unchecked.png', json_encode($response->message));
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits());
    }

    /**
     * @param array<string, mixed>|null $reply
     */
    #[TestWith([null])]
    #[TestWith([['nugget' => 'a reply without an image']])]
    #[TestWith([['image' => 'https://cdn.example.com/placeholder.png', 'nsfw_flag' => false, 'error' => true]])]
    public function testALaterTurnStillGetsItsImageWhenTheTurnBeforeHasNone(?array $reply): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)]);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $firstPrompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $this->attachToChannel($firstPrompt, $prompt);

        if ($reply !== null) {
            $this->createPromptMessage($reply, parentId: $firstPrompt->getId());
        }

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/second.png']]);
        $result = $this->runActivity($prompt, $client);

        $this->assertSame('https://cdn.example.com/second.png', $result['response'] ?? null, json_encode($result));
        $this->assertNull($client->sentPrompts[0]['previousImageUrl']);
        $this->assertSame(1, (int) $prompt->fresh()->is_public);
    }

    public function testABlockedPromptIsNotSentWithTheNextOne(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)]);
        $firstPrompt = $this->createPromptMessage([...$this->imagePrompt(), 'nsfw_flag' => true], isPublic: 0);
        $this->createPromptMessage(['image' => self::NSFW_IMAGE_URL], parentId: $firstPrompt->getId());
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $this->attachToChannel($firstPrompt, $prompt);
        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/second.png']]);

        $this->runActivity($prompt, $client);

        $this->assertCount(1, $client->sentPrompts);
        $this->assertSame([], $client->sentPrompts[0]['previousPrompts'] ?? []);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnImageProviderThatCannotBeReachedAnswersTheChatAndIsRefunded(bool $isLaterTurn): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)]);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);

        if ($isLaterTurn) {
            $this->attachToChannel($this->createPromptMessage($this->imagePrompt(), isPublic: 1), $prompt);
        }

        $client = $this->promptClient(error: new RuntimeException('Connection refused by SECRET-HOST'));
        $this->runActivity($prompt, $client);

        $this->assertAnsweredWithAnError($prompt);
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits());
    }

    public function testATextProviderThatCannotBeReachedAnswersTheChat(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)]);
        $prompt = $this->createPromptMessage([
            'prompt' => 'a poem about the sea',
            'type' => 'text-format',
            'ai_model' => ['key' => 'openai', 'value' => 'gpt-4o', 'name' => 'GPT'],
        ], isPublic: 1);
        $client = $this->promptClient(error: new RuntimeException('Connection refused by SECRET-HOST'));

        $this->runActivity($prompt, $client);

        $this->assertAnsweredWithAnError($prompt);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function testOverTheDailyLimitOnlyAUserWithACreditGetsAnImage(int $credits): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)]);
        $this->setCredits(['image' => ['fal-ai/flux' => $credits]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $app = app(Apps::class);
        $this->previousSettings['message-post-limit'] = $app->get('message-post-limit');
        // Every order of the day counts as one message less, and other tests leave orders behind.
        $app->set('message-post-limit', -100000);
        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/image.png']]);

        $this->runActivity($prompt, $client);

        $this->assertCount($credits, $client->sentPrompts);
        $this->assertSame(0, $this->credits()['image']['fal-ai/flux'] ?? 0);

        if ($credits === 0) {
            $this->assertAnsweredWithAnError($prompt);
        } else {
            $this->assertSame(1, (int) $prompt->fresh()->is_public);
        }
    }

    #[TestWith([true, 'updating'])]
    #[TestWith([false, 'updating'])]
    #[TestWith([true, 'updated'])]
    #[TestWith([false, 'updated'])]
    public function testARequestWhoseSaveFailedIsNotKept(bool $isWorkflow, string $failingStep): void
    {
        Queue::fake();
        $this->fakeModeration(
            [$this->moderationResult(sexual: false)],
            [self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'request-1'])]
        );
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('a giraffe walking through a city'), isPublic: 1);
        $hasFailed = false;
        Message::$failingStep(function (Message $message) use (&$hasFailed): void {
            if (! $hasFailed && isset($message->message['video_request_id'])) {
                $hasFailed = true;

                throw new RuntimeException('The database is down');
            }
        });

        $result = $this->sendVideo($prompt, $isWorkflow);
        $prompt->total_liked = 1;
        $prompt->save();

        $this->assertTrue($hasFailed);
        $this->assertFalse($result['result'] ?? null, json_encode($result));
        $this->assertSame(1, (int) $prompt->fresh()->total_liked);
        $this->assertArrayNotHasKey('video_request_id', $prompt->fresh()->message);
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], $this->credits());
    }

    public function testABlockedPromptStaysPrivateWhenItsReplyCannotBeWritten(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: true)]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        Message::creating(fn () => throw new RuntimeException('The database is down'));

        $this->runActivity($prompt);

        $this->assertSame(0, $prompt->children()->count());
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
    }

    public function testAnImageThatBreaksAfterItWasMadeIsRefunded(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)]);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        Message::creating(fn () => throw new RuntimeException('The database is down'));

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/image.png']]);
        $this->runActivity($prompt, $client);

        $this->assertSame(0, $prompt->children()->count());
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnImageTheChatAlreadyHasKeepsItsChargeWhenALaterStepFails(bool $isRightAfterTheCommit): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)]);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $fail = fn () => throw new RuntimeException('The queue is down');

        if ($isRightAfterTheCommit) {
            Message::created(fn (Message $reply) => $reply->getConnection()->afterCommit($fail));
        } else {
            Event::listen(UpdateUserProfileEvent::class, $fail);
        }

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/image.png']]);
        $this->runActivity($prompt, $client);

        $this->assertSame(1, $prompt->children()->count());
        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        $this->assertSame(['image' => ['fal-ai/flux' => 1]], $this->credits());
    }

    public function testAnExplicitImageInALaterTurnKeepsItsChargeWhenALaterStepFails(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false), $this->moderationResult(sexual: true)]);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $this->attachToChannel($this->createPromptMessage($this->imagePrompt(), isPublic: 1), $prompt);
        Event::listen(UpdateUserProfileEvent::class, fn () => throw new RuntimeException('The queue is down'));

        $this->runActivity($prompt, $this->promptClient(image: [['url' => 'https://cdn.example.com/image.png']]));

        $this->assertTrue($prompt->children()->sole()->message['nsfw_flag']);
        $this->assertSame(['image' => ['fal-ai/flux' => 1]], $this->credits());
    }

    public function testTheChatIsVisibleAgainWhenItsFilteredImageBreaks(): void
    {
        $this->fakeModeration(
            [$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)],
            [self::IMAGE_OPENAI_API_URL => Http::response(['error' => 'down'], 500)]
        );
        $prompt = $this->filterPrompt();
        // The notification about the failure is the step that breaks.
        Notification::swap(new class () extends NotificationFake {
            public function send($notifiables, $notification): void
            {
                throw new RuntimeException('The queue is down');
            }
        });

        $this->runActivity($prompt);

        $this->assertSame(0, $prompt->children()->count());
        $this->assertSame(0, (int) $prompt->channels()->sole()->is_deleted);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAVideoAnswerThatIsNotJsonIsRefunded(bool $isWorkflow): void
    {
        Queue::fake();
        $this->fakeModeration(
            [$this->moderationResult(sexual: false)],
            [self::VIDEO_API_URL . '/*' => Http::response('<html>Bad gateway</html>')]
        );
        $this->setCredits(['video' => ['fal-ai/veo3' => 2]]);
        $prompt = $this->createPromptMessage($this->videoPrompt('a giraffe walking through a city'), isPublic: 1);

        $result = $this->sendVideo($prompt, $isWorkflow);

        $this->assertFalse($result['result'] ?? null, json_encode($result));
        $this->assertSame(['video' => ['fal-ai/veo3' => 2]], $this->credits());
    }

    public function testAFilterResultThatIsNotJsonIsRefunded(): void
    {
        $this->fakeModeration(
            [$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)],
            [self::IMAGE_API_URL => Http::sequence()
                ->push(['request_id' => 'request-1'])
                ->push(['status' => 'COMPLETED'])
                ->push('<html>Bad gateway</html>')]
        );
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->filterPrompt(['key' => 'fal-ai', 'value' => 'fal-ai/flux', 'name' => 'Flux']);

        $this->runActivity($prompt);

        Http::assertSent(fn (Request $request): bool => ($request->data()['operation'] ?? null) === 'result');
        $this->assertAnsweredWithAnError($prompt);
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits());
    }

    public function testAnUncheckedImageInALaterTurnOfTheChatIsRefundedToo(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)], unavailableAfter: true);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $firstPrompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        $this->attachToChannel($firstPrompt, $prompt);

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/unchecked.png']]);
        $result = $this->runActivity($prompt, $client);

        $this->assertFalse($result['result'] ?? null, json_encode($result));
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits(), json_encode($result));
    }

    public function testAnUncheckedImageIsRefundedEvenWhenItsReplyCannotBeWritten(): void
    {
        $this->fakeModeration([$this->moderationResult(sexual: false)], unavailableAfter: true);
        $this->setCredits(['image' => ['fal-ai/flux' => 2]]);
        $prompt = $this->createPromptMessage($this->imagePrompt(), isPublic: 1);
        Message::creating(fn () => throw new RuntimeException('The database is down'));

        $client = $this->promptClient(image: [['url' => 'https://cdn.example.com/unchecked.png']]);
        $this->runActivity($prompt, $client);

        $this->assertSame(0, $prompt->children()->count());
        $this->assertSame(['image' => ['fal-ai/flux' => 2]], $this->credits());
    }

    #[TestWith([['gpt-image-1' => 2]])]
    #[TestWith([['fal-ai/another-model' => 1]])]
    public function testAFilterTheProviderFailedGivesBackOnlyWhatWasCharged(array $imageCredits): void
    {
        $this->fakeModeration(
            [$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)],
            [self::IMAGE_OPENAI_API_URL => Http::response(['error' => 'blocked'], 500)]
        );
        $this->setCredits(['image' => $imageCredits]);

        $this->runActivity($this->filterPrompt());

        Http::assertSent(fn (Request $request): bool => $request->url() === self::IMAGE_OPENAI_API_URL);
        $this->assertSame(['image' => $imageCredits], $this->credits());
    }

    public function testAPictureInTheParamsOfTheWorkflowIsNeverSentToTheProvider(): void
    {
        $this->fakeModeration(
            [$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)],
            [self::IMAGE_API_URL => Http::response(['error' => 'down'])]
        );
        $prompt = $this->filterPrompt();
        $prompt->message = [
            ...$prompt->message,
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/flux', 'name' => 'Flux'],
        ];
        $prompt->saveQuietly();

        $this->runActivity($prompt, params: ['additional_images' => ['https://cdn.example.com/unchecked.png']]);

        $sent = Http::recorded(fn (Request $request): bool => $request->url() === self::IMAGE_API_URL)->sole()[0];
        $this->assertSame('https://cdn.example.com/original.png', $sent['image_url']);
    }

    public function testAPictureAttachedWhileTheImageIsMadeIsNotPublishedWithIt(): void
    {
        $this->ensureMessageTypes(['prompt']);
        $prompt = $this->filterPrompt();
        $this->fakeModeration(array_fill(0, 3, $this->moderationResult(sexual: false)), [
            self::IMAGE_OPENAI_API_URL => function () use ($prompt) {
                $prompt->fresh()->addFileFromUrl('https://cdn.example.com/added-while-rendering.png', 'other');

                return Http::response([['url' => 'https://cdn.example.com/filtered.png']]);
            },
        ]);

        $result = $this->runActivity($prompt, params: ['email_template' => 'email', 'push_template' => 'push']);

        $this->assertTrue($result['result'] ?? null, json_encode($result));
        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        $this->assertSame('https://cdn.example.com/original.png', $prompt->fresh()->getFiles()->sole()->url);
    }

    public function testAFilteredImageThatCouldNotBeCheckedIsPrivateAndRefundedOnce(): void
    {
        $this->fakeModeration(
            [$this->moderationResult(sexual: false), $this->moderationResult(sexual: false)],
            [self::IMAGE_OPENAI_API_URL => Http::response([['url' => 'https://cdn.example.com/filtered.png']])],
            unavailableAfter: true
        );
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->runActivity($prompt);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        $this->assertSame(0, (int) $prompt->fresh()->is_public, 'An image nobody could check must stay private');

        $response = $prompt->children()->first();
        $this->assertNotNull($response);
        $this->assertTrue($response->message['error']);
        $this->assertStringContainsString('moderation is unavailable', $response->message['error_reason']);
        $this->assertSame(
            ['image' => ['gpt-image-1' => 2]],
            $this->credits(),
            'The charge goes back once, not once in the service and again in the activity'
        );
    }

    /**
     * @param array<int, array<string, mixed>> $moderationResults
     * @param array<string, mixed> $otherFakes
     */
    private function fakeModeration(
        array $moderationResults,
        array $otherFakes = [],
        bool $unavailableAfter = false
    ): void {
        $sequence = Http::sequence();

        foreach ($moderationResults as $result) {
            $sequence->push(['results' => [$result]]);
        }

        if ($unavailableAfter) {
            $sequence->whenEmpty(Http::response(['error' => 'down'], 500));
        }

        Http::fake([self::MODERATION_ENDPOINT => $sequence, ...$otherFakes]);
    }

    /**
     * @return array<string, mixed>
     */
    private function moderationResult(bool $sexual): array
    {
        return [
            'flagged' => $sexual,
            'categories' => ['sexual' => $sexual, 'sexual/minors' => false],
            'category_scores' => ['sexual' => $sexual ? 0.98 : 0.01, 'sexual/minors' => 0.0],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function videoPrompt(string $prompt): array
    {
        return [
            'prompt' => $prompt,
            'type' => 'video-format',
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/veo3', 'name' => 'Veo 3'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function imagePrompt(): array
    {
        return [
            'prompt' => 'a portrait of a woman',
            'type' => 'image-format',
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/flux', 'name' => 'Flux'],
        ];
    }

    /**
     * @param array<string, string> $model
     */
    private function filterPrompt(
        array $model = ['key' => 'openai', 'value' => 'gpt-image-1', 'name' => 'GPT Image']
    ): Message {
        $prompt = $this->createPromptMessage([
            'prompt' => 'make it a cartoon',
            'type' => 'image-format',
            'ai_model' => $model,
            'ai_image' => ['https://cdn.example.com/original.png'],
        ], isPublic: 1);
        $prompt->addFileFromUrl('https://cdn.example.com/original.png', 'image');
        $this->attachToChannel($prompt);

        return $prompt;
    }

    private function assertAnsweredWithAnError(Message $prompt): void
    {
        $response = $prompt->children()->sole()->message;
        $this->assertTrue($response['error'], json_encode($response));
        $this->assertFalse($response['nsfw_flag']);
        $this->assertStringNotContainsString('SECRET-HOST', json_encode($response));
        $this->assertArrayNotHasKey('nsfw_flag', $prompt->fresh()->message);
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
    }

    private function setCredits(array $credits): void
    {
        auth()->user()->set('order_credits', $credits);
    }

    private function credits(): mixed
    {
        return auth()->user()->fresh()->get('order_credits');
    }

    private function attachToChannel(Message ...$prompts): void
    {
        $user = auth()->user();
        $channel = Channel::create([
            'apps_id' => $prompts[0]->apps_id,
            'companies_id' => $prompts[0]->companies_id,
            'users_id' => $user->getId(),
            'name' => 'Moderation test',
            'slug' => 'moderation-test-' . $prompts[0]->getId(),
            'description' => 'test',
            'entity_namespace' => Users::class,
            'entity_id' => $user->getId(),
        ]);

        // Two prompts saved in the same second are not seen as a previous turn and the next one.
        $prompts[0]->created_at = now()->subMinute();
        $prompts[0]->saveQuietly();

        foreach ($prompts as $prompt) {
            $channel->messages()->attach($prompt->getId(), ['users_id' => $user->getId()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runActivity(Message $prompt, ?PromptClient $client = null, array $params = []): array
    {
        $app = app(Apps::class);
        $activity = $this->activity($client);
        $this->setIntegration(
            $app,
            IntegrationsEnum::PROMPT_MINE,
            PromptMineHandler::class,
            $activity->integrationCompany($app, $prompt),
            auth()->user()
        );

        return $activity->execute($prompt, $app, $params);
    }

    private function isSentToTheVideoProvider(Request $request): bool
    {
        return str_starts_with($request->url(), self::VIDEO_API_URL);
    }

    /**
     * The two ways in: the workflow activity, and the service behind the chat.
     *
     * @return array<string, mixed>
     */
    private function sendVideo(Message $prompt, bool $isWorkflow, bool $isQueueDown = false): array
    {
        if (! $isWorkflow) {
            return $this->videoService($prompt, $isQueueDown)->execute();
        }

        $app = app(Apps::class);
        $this->setIntegration(
            $app,
            IntegrationsEnum::PROMPT_MINE,
            PromptMineHandler::class,
            $prompt->company,
            auth()->user()
        );

        return $this->videoWorkflow($isQueueDown)->execute($prompt, $app, []);
    }

    private function videoService(Message $prompt, bool $isQueueDown): VideoCreationService
    {
        if (! $isQueueDown) {
            return new VideoCreationService(app(Apps::class), $prompt, []);
        }

        return new class (app(Apps::class), $prompt, []) extends VideoCreationService {
            protected function scheduleVideoProcessingCheck(
                Message $entity,
                AppInterface $app,
                string $requestId,
                string $videoModel,
                array $params
            ): void {
                throw new RuntimeException('The queue is down');
            }
        };
    }

    private function videoWorkflow(bool $isQueueDown): PromptVideoFilterActivity
    {
        if (! $isQueueDown) {
            return new PromptVideoFilterActivity(0, now()->toDateTimeString(), new StoredWorkflow(), []);
        }

        return new class (0, now()->toDateTimeString(), new StoredWorkflow(), []) extends PromptVideoFilterActivity {
            protected function scheduleVideoProcessingCheck(
                Message $entity,
                AppInterface $app,
                string $requestId,
                string $videoModel,
                array $params
            ): void {
                throw new RuntimeException('The queue is down');
            }
        };
    }

    /**
     * @param array<string, mixed> $chat
     * @param array<int|string, mixed> $image
     */
    private function promptClient(array $chat = [], array $image = [], ?Throwable $error = null): PromptClient
    {
        return new class (app(Apps::class), $chat, $image, $error) extends PromptClient {
            /**
             * @var array<int, array<string, mixed>>
             */
            public array $sentPrompts = [];

            public function __construct(
                AppInterface $app,
                private array $chat,
                private array $image,
                private ?Throwable $error
            ) {
                parent::__construct($app);
            }

            public function generateChatResponse(array $messages, array $aiModel): array
            {
                return $this->error === null ? $this->chat : throw $this->error;
            }

            public function generateImage(
                string $provider,
                string $model,
                string $prompt,
                $params = []
            ): array {
                $this->sentPrompts[] = $params;

                return $this->error === null ? $this->image : throw $this->error;
            }

            public function continueImageChat(
                string $previousImageUrl,
                array $previousPrompts,
                string $newPrompt,
                string $model = '',
                bool $subscribe = true,
                array $additionalParams = []
            ): array {
                $this->sentPrompts[] = ['previousImageUrl' => $previousImageUrl, 'previousPrompts' => $previousPrompts];

                return $this->image;
            }
        };
    }

    /**
     * The activity runs under the app's global company when one is configured, so the integration
     * has to live on whichever company the activity resolves for this message.
     */
    private function activity(?PromptClient $client): LLMMessageResponseActivity
    {
        $activity = new class (0, now()->toDateTimeString(), new StoredWorkflow(), []) extends LLMMessageResponseActivity {
            public ?PromptClient $stubClient = null;

            public function integrationCompany(AppInterface $app, Message $message): Companies
            {
                return $this->getCompany($app, $message);
            }

            protected function promptClient(Message $message): PromptClient
            {
                return $this->stubClient ?? parent::promptClient($message);
            }
        };
        $activity->stubClient = $client;

        return $activity;
    }
}
