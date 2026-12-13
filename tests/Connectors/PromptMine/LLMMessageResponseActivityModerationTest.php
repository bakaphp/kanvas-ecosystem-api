<?php

declare(strict_types=1);

namespace Tests\Connectors\PromptMine;

use Baka\Contracts\AppInterface;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\PromptMine\Enums\ConfigurationEnum;
use Kanvas\Connectors\PromptMine\Handlers\PromptMineHandler;
use Kanvas\Connectors\PromptMine\Workflows\Activities\LLMMessageResponseActivity;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\Connectors\PromptMine\Concerns\CreatesPromptMessages;
use Tests\Connectors\Traits\HasIntegrationCompany;
use Tests\TestCase;

final class LLMMessageResponseActivityModerationTest extends TestCase
{
    use CreatesPromptMessages;
    use HasIntegrationCompany;

    private const string VIDEO_API_URL = 'https://video-proxy.test';

    public function testAnExplicitVideoPromptIsBlockedBeforeAnythingIsGeneratedOrCharged(): void
    {
        [$app, $user, $activity] = $this->prepareActivity();
        Http::fake([
            'https://api.openai.com/v1/moderations' => Http::response(['results' => [[
                'flagged' => true,
                'categories' => ['sexual' => true, 'sexual/minors' => false],
                'category_scores' => ['sexual' => 0.98, 'sexual/minors' => 0.0],
            ]]]),
        ]);
        $user->set('order_credits', ['video' => ['fal-ai/veo3' => 2]]);

        $prompt = $this->createPromptMessage([
            'prompt' => 'show the woman with nothing on',
            'type' => 'video-format',
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/veo3', 'name' => 'Veo 3'],
        ], isPublic: 1);

        $result = $activity->execute($prompt, $app, []);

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
            $user->fresh()->get('order_credits'),
            'Nothing was charged, so a blocked prompt must not refund a credit either'
        );
    }

    public function testASubmittedVideoIsProcessingAndKeepsItsCharge(): void
    {
        [$app, $user, $activity] = $this->prepareActivity();
        Queue::fake();
        Http::fake([
            'https://api.openai.com/v1/moderations' => Http::response($this->cleanModeration()),
            self::VIDEO_API_URL . '/*' => Http::response(['request_id' => 'video-request-1']),
        ]);
        $user->set('order_credits', ['video' => ['fal-ai/veo3' => 2]]);

        $prompt = $this->createPromptMessage([
            'prompt' => 'a giraffe walking through a city',
            'type' => 'video-format',
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/veo3', 'name' => 'Veo 3'],
        ], isPublic: 1);

        $result = $activity->execute($prompt, $app, []);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertTrue($result['result'], 'A video that is still rendering is not an error');
        Queue::assertPushed(CallQueuedClosure::class);

        $prompt->refresh();
        $this->assertSame('video-request-1', $prompt->message['video_request_id']);
        $this->assertSame(0, (int) $prompt->is_public, 'The video only goes public after its frames are moderated');
        $this->assertFalse($prompt->children()->first()->message['error']);

        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 1]],
            $user->fresh()->get('order_credits'),
            'The first video in a chat must be charged like any other'
        );
    }

    public function testAFailedVideoSubmitIsRefundedExactlyOnce(): void
    {
        [$app, $user, $activity] = $this->prepareActivity();
        Queue::fake();
        Http::fake([
            'https://api.openai.com/v1/moderations' => Http::response($this->cleanModeration()),
            self::VIDEO_API_URL . '/*' => Http::response(['error' => 'provider unavailable'], 503),
        ]);
        $user->set('order_credits', ['video' => ['fal-ai/veo3' => 2]]);

        $prompt = $this->createPromptMessage([
            'prompt' => 'a giraffe walking through a city',
            'type' => 'video-format',
            'ai_model' => ['key' => 'fal-ai', 'value' => 'fal-ai/veo3', 'name' => 'Veo 3'],
        ], isPublic: 1);

        $result = $activity->execute($prompt, $app, []);

        $this->assertArrayHasKey('result', $result, json_encode($result));
        $this->assertFalse($result['result']);
        Queue::assertNotPushed(CallQueuedClosure::class);

        $response = $prompt->fresh()->children()->first();
        $this->assertNotNull($response, 'A failed submit still answers the chat, so it is never left waiting');
        $this->assertTrue($response->message['error']);

        $this->assertSame(
            ['video' => ['fal-ai/veo3' => 2]],
            $user->fresh()->get('order_credits'),
            'The charge is returned once, not once per layer that saw the failure'
        );
    }

    /**
     * @return array{0: Apps, 1: Users, 2: LLMMessageResponseActivity}
     */
    private function prepareActivity(): array
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $activity = $this->activity();
        $this->setIntegration(
            $app,
            IntegrationsEnum::PROMPT_MINE,
            PromptMineHandler::class,
            $activity->integrationCompany($app, $user->getCurrentCompany()),
            $user
        );
        $app->set('PROMPT_VIDEO_API_URL', self::VIDEO_API_URL);
        $app->set(ConfigurationEnum::BASE_URL->value, self::VIDEO_API_URL);
        config(['ai.providers.openai.key' => 'test-openai-key']);
        Http::preventStrayRequests();

        return [$app, $user, $activity];
    }

    private function cleanModeration(): array
    {
        return ['results' => [[
            'flagged' => false,
            'categories' => ['sexual' => false, 'sexual/minors' => false],
            'category_scores' => ['sexual' => 0.01, 'sexual/minors' => 0.0],
        ]]];
    }

    /**
     * The activity runs under the app's global company when one is configured, so the integration
     * has to live on that company rather than the test user's.
     */
    private function activity(): LLMMessageResponseActivity
    {
        return new class (0, now()->toDateTimeString(), new StoredWorkflow(), []) extends LLMMessageResponseActivity {
            public function integrationCompany(AppInterface $app, Companies $fallback): Companies
            {
                return $this->getCompany($app, $fallback);
            }
        };
    }
}
