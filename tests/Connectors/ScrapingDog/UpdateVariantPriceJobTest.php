<?php

declare(strict_types=1);

namespace Tests\Connectors\ScrapingDog;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\ScrapingDog\Jobs\UpdateVariantPriceJob;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Support\Setup as InventorySetup;
use Kanvas\Inventory\Warehouses\Models\Warehouses;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\ReceiverWebhookCall;
use Tests\TestCase;

final class UpdateVariantPriceJobTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'inventory', 'workflow'];

    public function testACallerNeverRunsTheUpdateWhileAnotherIsRunningIt(): void
    {
        $call = $this->receiverCall('B0TESTLOCK' . random_int(1000, 9999));
        $key = 'update_v1_' . $call->payload['sku'] . ':' . app(Apps::class)->getId();
        $running = Cache::lock($key . ':lock', 120);
        $running->get();

        try {
            $job = $this->job($call);

            $this->assertSame([], $job->handle());
            $this->assertSame(0, $job->updates);
        } finally {
            $running->release();
            Cache::forget($key);
        }
    }

    public function testTheUpdateRunsOnceAndTheNextCallerGetsItsResult(): void
    {
        $call = $this->receiverCall('B0TESTONCE' . random_int(1000, 9999));
        $key = 'update_v1_' . $call->payload['sku'] . ':' . app(Apps::class)->getId();

        try {
            $first = $this->job($call);
            $second = $this->job($call);

            $this->assertSame(['sku' => $call->payload['sku']], $first->handle());
            $this->assertSame(['sku' => $call->payload['sku']], $second->handle());
            $this->assertSame(1, $first->updates);
            $this->assertSame(0, $second->updates);
        } finally {
            Cache::forget($key);
        }
    }

    private function receiverCall(string $sku): ReceiverWebhookCall
    {
        $app = app(Apps::class);
        /** @var Users $user */
        $user = auth()->user();
        $company = $user->getCurrentCompany();

        new InventorySetup($app, $user, $company)->run();

        $receiver = ReceiverWebhook::factory()
            ->app($app->getId())
            ->user($user->getId())
            ->company($company->getId())
            ->create([
                'configuration' => [
                    'channel_id' => Channels::fromApp($app)->fromCompany($company)->firstOrFail()->getId(),
                    'warehouse_id' => Warehouses::fromApp($app)->fromCompany($company)->firstOrFail()->getId(),
                ],
            ]);

        return ReceiverWebhookCall::create([
            'receiver_webhooks_id' => $receiver->getId(),
            'url' => 'https://localhost/receiver',
            'headers' => [],
            'payload' => ['sku' => $sku],
            'status' => 'pending',
        ]);
    }

    private function job(ReceiverWebhookCall $call): UpdateVariantPriceJob
    {
        return new class ($call) extends UpdateVariantPriceJob {
            protected const int UPDATE_LOCK_WAIT_SECONDS = 0;

            public int $updates = 0;

            protected function updateVariant(string $sku): array
            {
                $this->updates++;

                return ['sku' => $sku];
            }
        };
    }
}
