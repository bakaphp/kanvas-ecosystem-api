<?php

declare(strict_types=1);

namespace Tests\Connectors\SightEngine;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Connectors\PromptMine\Handlers\PromptMineHandler;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Workflows\Activities\CheckMessageContentActivity;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;

#[Group('serial')]
final class CheckMessageContentActivityTest extends TestCase
{
    use CreatesPromptMessages;
    use DatabaseTransactions;
    use HasIntegrationCompany;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'social', 'workflow'];

    private const array SETTINGS = [
        'enable-image-moderation' => 1,
        'image-moderation-field' => 'image',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $previousSettings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $app = app(Apps::class);

        foreach (self::SETTINGS as $key => $value) {
            $this->previousSettings[$key] = $app->get($key);
            $app->set($key, $value);
        }

        config([
            'services.sightengine.api_user' => 'user',
            'services.sightengine.api_secret' => 'secret',
            'services.sightengine.image_moderation.api_url' => 'https://api.sightengine.com/1.0/check.json',
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $app = app(Apps::class);

        foreach ($this->previousSettings as $key => $value) {
            $value === null ? $app->del($key) : $app->set($key, $value);
        }

        parent::tearDown();
    }

    public function testAFlaggedMessageIsPersistedAsPrivateAndDeleted(): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response($this->imageResult(sexualDisplay: 0.93))]);
        $message = $this->childMessage();

        $result = $this->runActivity($message);

        $this->assertFalse($result['is_public'], json_encode($result));
        $stored = Message::withoutGlobalScopes()->find($message->getId());
        $this->assertSame(0, (int) $stored->is_public, 'The takedown must reach the database');
        $this->assertSame(1, (int) $stored->is_deleted);
    }

    public function testAChannelWhoseLastMessageIsTakenDownGoesBackToTheOneBefore(): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response($this->imageResult(sexualDisplay: 0.93))]);
        $message = $this->childMessage();
        $root = $message->parent;
        $root->created_at = now()->subMinute();
        $root->saveQuietly();
        $user = auth()->user();
        $channel = Channel::create([
            'apps_id' => $message->apps_id,
            'companies_id' => $message->companies_id,
            'users_id' => $user->getId(),
            'name' => 'Moderation test',
            'slug' => 'moderation-test-' . $message->getId(),
            'description' => 'test',
            'entity_namespace' => Users::class,
            'entity_id' => $user->getId(),
        ]);
        $channel->addMessage($root);
        $channel->addMessage($message);

        $this->runActivity($message);

        $this->assertSame($root->getId(), (int) $channel->fresh()->last_message_id);
    }

    public function testACleanMessageIsLeftAlone(): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response($this->imageResult(sexualDisplay: 0.01))]);
        $message = $this->childMessage();

        $this->runActivity($message);

        $stored = Message::withoutGlobalScopes()->find($message->getId());
        $this->assertSame(1, (int) $stored->is_public);
        $this->assertSame(0, (int) $stored->is_deleted);
    }

    public function testABlockThatCouldNotBeSavedIsThrownSoTheQueueTriesAgain(): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response($this->imageResult(sexualDisplay: 0.93))]);
        $message = $this->childMessage();
        Message::saving(fn (Message $saved) => $saved->getId() === $message->getId()
            ? throw new RuntimeException('The database is down')
            : null);

        $this->expectExceptionMessage('The database is down');

        $this->runActivity($message);
    }

    public function testAScanThatFailedIsReportedAndLeavesTheMessageAlone(): void
    {
        Http::fake(['api.sightengine.com/*' => Http::response('', 503)]);
        $message = $this->childMessage();

        $result = $this->runActivity($message);

        $this->assertFalse($result['result'], json_encode($result));
        $this->assertStringContainsString('The content check failed', $result['message']);
        $this->assertSame(1, (int) Message::withoutGlobalScopes()->find($message->getId())->is_public);
    }

    private function childMessage(): Message
    {
        $root = $this->createPromptMessage(['prompt' => 'a prompt']);

        return $this->createPromptMessage(['image' => 'https://cdn.example.com/image.png'], parentId: $root->getId());
    }

    /**
     * @return array<string, mixed>
     */
    private function runActivity(Message $message): array
    {
        $app = app(Apps::class);
        $activity = new CheckMessageContentActivity(0, now()->toDateTimeString(), new StoredWorkflow(), []);
        $this->setIntegration(
            $app,
            IntegrationsEnum::PROMPT_MINE,
            PromptMineHandler::class,
            $this->activityCompany($app, $message),
            auth()->user()
        );

        return $activity->execute($message, $app, []);
    }

    private function activityCompany(Apps $app, Message $message): Companies
    {
        $branchId = $app->get(AppSettingsEnums::GLOBAL_USER_REGISTRATION_ASSIGN_GLOBAL_COMPANY->getValue());

        try {
            return CompaniesBranches::getById($branchId)->company;
        } catch (ModelNotFoundException $e) {
            return $message->company;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function imageResult(float $sexualDisplay): array
    {
        return [
            'status' => 'success',
            'nudity' => ['sexual_activity' => 0.0, 'sexual_display' => $sexualDisplay, 'erotica' => 0.0],
            'weapon' => ['classes' => ['firearm' => 0.0]],
            'gore' => ['prob' => 0.0],
            'violence' => ['prob' => 0.0],
        ];
    }
}
