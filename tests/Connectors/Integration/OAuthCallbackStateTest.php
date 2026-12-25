<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Contracts\OAuthProviderFactory;
use Kanvas\Connectors\Internal\Jobs\OAuthCallbackJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;
use Tests\TestCase;

final class OAuthCallbackStateTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'workflow'];

    public function testACallbackMustBringTheStateOfTheStartedConnection(): void
    {
        $user = auth()->user();
        $action = WorkflowAction::firstOrCreate(['model_name' => OAuthCallbackJob::class], ['name' => 'OAuth Callback']);
        $receiver = ReceiverWebhook::factory()
            ->app(app(Apps::class)->getId())
            ->user($user->getId())
            ->company($user->getCurrentCompany()->getId())
            ->create([
                'action_id' => $action->getId(),
                'configuration' => ['oauth_provider' => 'facebook'],
            ]);
        $key = OAuthProviderFactory::make($receiver)->getStateKeyPrefix() . ':' . $receiver->uuid;
        Redis::setex($key, 60, json_encode(['nonce' => 'started-here']));

        foreach (['', '?state=another'] as $query) {
            $response = $this->finish($receiver, $query)->assertStatus(400);
            $this->assertStringContainsString('does not match a connection started here', $response->getContent());
            $this->assertNotNull(Redis::get($key));
        }

        // The right state goes on to the provider, which refuses this one for having no code.
        $response = $this->finish($receiver, '?state=started-here');
        $this->assertStringNotContainsString('does not match a connection started here', $response->getContent());
        $this->assertNull(Redis::get($key));
    }

    private function finish(ReceiverWebhook $receiver, string $query): TestResponse
    {
        return $this->get('/v1/oauth/' . $receiver->uuid . '/callback' . $query);
    }
}
