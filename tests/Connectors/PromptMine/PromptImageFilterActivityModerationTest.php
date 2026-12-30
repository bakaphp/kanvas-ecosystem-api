<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Baka\Contracts\AppInterface;
use Baka\Http\SafeUrlFetcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\PromptMine\Actions\MessageOrderFulfillmentAction;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Handlers\PromptMineHandler;
use Kanvas\Connectors\PromptMine\Notifications\ImageProcessingPushNotification;
use Kanvas\Connectors\PromptMine\Workflows\Activities\PromptImageFilterActivity;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Laravel\Ai\AnonymousAgent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;

#[Group('serial')]
final class PromptImageFilterActivityModerationTest extends TestCase
{
    use CreatesPromptMessages;
    use DatabaseTransactions;
    use HasIntegrationCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'social', 'workflow'];

    private const string MODERATION_ENDPOINT = 'https://api.openai.com/v1/moderations';
    private const string IMAGE_API_URL = 'https://image-proxy.test/api/image/fal-ai/image-to-image';
    private const string IMAGE_OPENAI_API_URL = 'https://image-proxy.test/openai';
    private const array TEMPLATES = ['email_template' => 'email', 'push_template' => 'push'];
    private const array SETTINGS = [
        'PROMPT_IMAGE_WAIT_TIME' => 0,
        'PROMPT_IMAGE_API_URL' => self::IMAGE_API_URL,
        'PROMPT_IMAGE_API_URL_OPENAI' => self::IMAGE_OPENAI_API_URL,
        'cloud-cdn' => 'https://cdn.example.com',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $previousSettings = [];
    private mixed $previousOrderCredits = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);

        foreach (self::SETTINGS as $key => $value) {
            $this->previousSettings[$key] = $app->get($key);
            $app->set($key, $value);
        }

        $this->previousOrderCredits = auth()->user()->get('order_credits');
        config(['ai.providers.openai.key' => 'test-openai-key']);
        Notification::fake();
        AnonymousAgent::fake(array_fill(0, 5, 'A generated title'));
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

    public function testAFlaggedInputImageIsRejectedBeforeAnythingIsCharged(): void
    {
        Http::fake([self::MODERATION_ENDPOINT => fn (Request $request) => Http::response(
            $this->moderationBody(sexual: ! is_string($request['input']))
        )]);
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->runWithInputImage($prompt);

        $this->assertFalse($result['result'], json_encode($result));
        $this->assertStringContainsString('Input image flagged as NSFW', $result['message']);
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits(), 'A rejected input is never charged');
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        Http::assertSentCount(2);
    }

    public function testAFlaggedPromptIsRejectedBeforeAnythingIsCharged(): void
    {
        Http::fake([self::MODERATION_ENDPOINT => fn (Request $request) => Http::response(
            $this->moderationBody(sexual: is_string($request['input']))
        )]);
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->runWithInputImage($prompt);

        $this->assertFalse($result['result'], json_encode($result));
        $this->assertStringContainsString('Prompt flagged as NSFW', $result['message']);
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        Http::assertSentCount(1);
    }

    public function testAnInputImageThatCouldNotBeCheckedIsNeitherUsedNorCharged(): void
    {
        Http::fake([self::MODERATION_ENDPOINT => Http::response(['error' => 'down'], 500)]);
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->runWithInputImage($prompt);

        $this->assertFalse($result['result'], json_encode($result));
        $this->assertStringContainsString('moderation is unavailable', $result['message']);
        $this->assertTrue($result['moderation_unavailable']);
        $stored = $prompt->fresh();
        $this->assertSame(0, (int) $stored->is_public);
        $this->assertTrue($stored->message['error']);
        $this->assertArrayNotHasKey('nsfw_flag', $stored->message);
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
    }

    public function testAFlaggedFilteredImageIsNeverPublishedAndKeepsItsCharge(): void
    {
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->rejectOutput($prompt, ModerationVerdictEnum::BLOCKED);

        $this->assertFalse($result['result']);
        $stored = $prompt->fresh();
        $this->assertSame(0, (int) $stored->is_public);
        $this->assertTrue($stored->message['nsfw_flag']);
        $this->assertSame(['image' => ['gpt-image-1' => 1]], $this->credits());
        $this->assertSame(0, $stored->children()->count(), 'No nugget is created for a rejected image');
    }

    public function testAFilteredImageThatCouldNotBeCheckedIsNeverPublishedAndIsRefunded(): void
    {
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->rejectOutput($prompt, ModerationVerdictEnum::UNAVAILABLE);

        $this->assertFalse($result['result']);
        $stored = $prompt->fresh();
        $this->assertSame(0, (int) $stored->is_public);
        $this->assertTrue($stored->message['error']);
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
        $this->assertSame(0, $stored->children()->count());
    }

    /**
     * @param array<int, string> $otherPictures
     * @param array<int, string>|string $sentPictures
     */
    #[TestWith([[], 'https://cdn.example.com/input.png'])]
    #[TestWith([
        ['https://cdn.example.com/second-input.png'],
        ['https://cdn.example.com/second-input.png', 'https://cdn.example.com/input.png'],
    ])]
    public function testOnlyThePicturesOfThePostAreSentToTheProvider(
        array $otherPictures,
        array|string $sentPictures
    ): void {
        Http::fake([
            self::MODERATION_ENDPOINT => Http::response($this->moderationBody(sexual: false)),
            self::IMAGE_API_URL => Http::response(['error' => 'down']),
        ]);
        $prompt = $this->filterPrompt(['key' => 'fal-ai', 'value' => 'flux', 'name' => 'Flux']);
        $prompt->addFileFromUrl('https://cdn.example.com/input.png', 'image');

        foreach ($otherPictures as $index => $url) {
            $prompt->addFileFromUrl($url, "other-{$index}");
        }

        $this->runActivity($prompt, ['additional_images' => ['https://cdn.example.com/unchecked.png']]);

        $sent = Http::recorded(fn (Request $request): bool => $request->url() === self::IMAGE_API_URL)->sole()[0];
        $this->assertSame($sentPictures, $sent['image_url']);
    }

    public function testAPictureTheProviderRefusedIsRefundedAndItsOwnerIsTold(): void
    {
        SafeUrlFetcher::fake(fn (string $url): string => 'the picture');
        Http::fake([
            self::MODERATION_ENDPOINT => Http::response($this->moderationBody(sexual: false)),
            self::IMAGE_OPENAI_API_URL => Http::response(['error' => 'refused'], 400),
        ]);
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        $result = $this->runWithInputImage($prompt, self::TEMPLATES);

        $this->assertFalse($result['result'], json_encode($result));
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
        Notification::assertSentTo($prompt->user, ImageProcessingPushNotification::class);
    }

    /**
     * @param array<string, string> $model
     */
    #[TestWith([['key' => 'openai', 'value' => 'gpt-image-1', 'name' => 'GPT Image']])]
    #[TestWith([['key' => 'fal-ai', 'value' => 'flux', 'name' => 'Flux']])]
    public function testAnAnswerWithoutAnImageIsRefunded(array $model): void
    {
        SafeUrlFetcher::fake(fn (string $url): string => 'the picture');
        Http::fake([
            self::MODERATION_ENDPOINT => Http::response($this->moderationBody(sexual: false)),
            self::IMAGE_API_URL => Http::sequence()
                ->push(['request_id' => 'request-1'])
                ->push(['status' => 'COMPLETED'])
                ->push('<html>Bad gateway</html>'),
            self::IMAGE_OPENAI_API_URL => Http::response(['data' => 'unexpected']),
        ]);
        $this->setCredits(['image' => [$model['value'] => 2]]);
        $prompt = $this->filterPrompt($model);

        $result = $this->runWithInputImage($prompt, self::TEMPLATES);

        $this->assertFalse($result['result'], json_encode($result));
        $this->assertSame(['image' => [$model['value'] => 2]], $this->credits());
        $this->assertSame(0, (int) $prompt->fresh()->is_public);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnImageIsNotRefundedWhenAStepAfterItsPublicationFails(bool $isRightAfterTheCommit): void
    {
        $this->fakeFinishedImage();
        $this->ensureMessageTypes();
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();

        if ($isRightAfterTheCommit) {
            Message::created(function (Message $nugget): void {
                $nugget->getConnection()->afterCommit(fn () => throw new RuntimeException('The queue is down'));
            });
        } else {
            MessageType::fromApp(app(Apps::class))->where('verb', 'prompt')->update(['verb' => 'prompt-renamed']);
        }

        $result = $this->runWithInputImage($prompt, self::TEMPLATES);

        $this->assertSame($isRightAfterTheCommit, $result['result'] ?? null, json_encode($result));
        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        $this->assertSame(1, $prompt->children()->count());
        $this->assertSame(['image' => ['gpt-image-1' => 1]], $this->credits());
        Notification::assertSentTo($prompt->user, ImageProcessingPushNotification::class);
    }

    public function testAnImageWhoseReplyCannotBeSavedIsNotPublishedAndIsRefunded(): void
    {
        $this->fakeFinishedImage();
        $this->ensureMessageTypes();
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();
        Message::creating(fn () => throw new RuntimeException('The database is down'));

        $this->runWithInputImage($prompt, self::TEMPLATES);

        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertSame(0, $prompt->children()->count());
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
    }

    public function testAnImageWhosePostCannotBeSavedLeavesNoPublicCopy(): void
    {
        $this->fakeFinishedImage();
        $this->ensureMessageTypes();
        $this->setCredits(['image' => ['gpt-image-1' => 2]]);
        $prompt = $this->filterPrompt();
        Message::updating(function (Message $message) use ($prompt): void {
            if ($prompt->is($message) && (int) $message->is_public === 1) {
                throw new RuntimeException('The database is down');
            }
        });

        $this->runWithInputImage($prompt, self::TEMPLATES);

        $this->assertSame(0, (int) $prompt->fresh()->is_public);
        $this->assertSame(0, $prompt->children()->count());
        $this->assertSame(['image' => ['gpt-image-1' => 2]], $this->credits());
    }

    public function testAPictureAttachedWhileTheImageIsMadeIsNotPublishedWithIt(): void
    {
        Http::fake([self::MODERATION_ENDPOINT => Http::response($this->moderationBody(sexual: false))]);
        $this->ensureMessageTypes();
        $prompt = $this->filterPrompt();
        $prompt->addFileFromUrl('https://cdn.example.com/input.png', 'image');
        $checkedFileId = $prompt->getFiles()->sole()->filesystem_id;
        $prompt->addFileFromUrl('https://cdn.example.com/added-while-rendering.png', 'other');
        $filesystem = new Filesystem();
        $filesystem->path = 'out.png';

        $this->activity()->chargeAndFinalize($prompt, $filesystem, [$checkedFileId]);

        $this->assertSame(1, (int) $prompt->fresh()->is_public);
        $this->assertSame('https://cdn.example.com/input.png', $prompt->fresh()->getFiles()->sole()->url);
    }

    private function fakeFinishedImage(): void
    {
        SafeUrlFetcher::fake(fn (string $url): string => 'the picture');
        Http::fake([
            self::MODERATION_ENDPOINT => Http::response($this->moderationBody(sexual: false)),
            self::IMAGE_OPENAI_API_URL => Http::response([['b64_json' => base64_encode('the image')]]),
        ]);
        config(['filesystems.disks.s3' => [
            ...config('filesystems.disks.s3'),
            'key' => 'test', 'secret' => 'test', 'region' => 'us-east-1', 'bucket' => 'test',
        ]]);
        $disk = Storage::fake('s3');
        Storage::extend('s3', fn () => $disk);
        Storage::extend('gcs', fn () => $disk);
    }

    private function ensureMessageTypes(): void
    {
        $app = app(Apps::class);

        foreach (['prompt', 'chat-response'] as $verb) {
            if (! MessageType::fromApp($app)->where('verb', $verb)->exists()) {
                MessageType::factory()->create(['apps_id' => $app->getId(), 'verb' => $verb, 'name' => $verb]);
            }
        }
    }

    private function runWithInputImage(Message $prompt, array $params = []): array
    {
        $prompt->addFileFromUrl('https://cdn.example.com/input.png', 'image');

        return $this->runActivity($prompt, $params);
    }

    private function runActivity(Message $prompt, array $params): array
    {
        $activity = $this->activity();
        $this->setIntegration(
            app(Apps::class),
            IntegrationsEnum::PROMPT_MINE,
            PromptMineHandler::class,
            $activity->integrationCompany(app(Apps::class), $prompt),
            auth()->user()
        );

        return $activity->execute($prompt, app(Apps::class), $params);
    }

    private function rejectOutput(Message $prompt, ModerationVerdictEnum $verdict): array
    {
        Http::fake([
            self::MODERATION_ENDPOINT => $verdict === ModerationVerdictEnum::BLOCKED
                ? Http::response($this->moderationBody(sexual: true))
                : Http::response(['error' => 'down'], 500),
        ]);
        $filesystem = new Filesystem();
        $filesystem->path = 'out.png';

        return $this->activity()->chargeAndFinalize($prompt, $filesystem);
    }

    /**
     * @param array<string, string> $model
     */
    private function filterPrompt(
        array $model = ['key' => 'openai', 'value' => 'gpt-image-1', 'name' => 'GPT Image']
    ): Message {
        return $this->createPromptMessage([
            'prompt' => 'make it a cartoon',
            'type' => 'image-format',
            'ai_model' => $model,
        ], isPublic: 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function moderationBody(bool $sexual): array
    {
        return ['results' => [[
            'flagged' => $sexual,
            'categories' => ['sexual' => $sexual, 'sexual/minors' => false],
            'category_scores' => ['sexual' => $sexual ? 0.97 : 0.01, 'sexual/minors' => 0.0],
        ]]];
    }

    private function setCredits(array $credits): void
    {
        auth()->user()->set('order_credits', $credits);
    }

    private function credits(): mixed
    {
        return auth()->user()->fresh()->get('order_credits');
    }

    private function activity(): PromptImageFilterActivity
    {
        return new class (0, now()->toDateTimeString(), new StoredWorkflow(), []) extends PromptImageFilterActivity {
            public function integrationCompany(AppInterface $app, Model $entity): Companies
            {
                return $this->getCompany($app, $entity);
            }

            /**
             * @param array<int, int> $checkedFileIds
             */
            public function chargeAndFinalize(
                Message $entity,
                Filesystem $filesystem,
                array $checkedFileIds = []
            ): array {
                $this->app = app(Apps::class);
                $this->checkedFileIds = $checkedFileIds;
                $this->charge = new MessageOrderFulfillmentAction($entity);
                $this->charge->execute('image');

                return $this->finalizeProcessing(
                    $entity,
                    $filesystem,
                    'https://cdn.example.com/original.png',
                    params: ['email_template' => 'email', 'push_template' => 'push']
                );
            }
        };
    }
}
