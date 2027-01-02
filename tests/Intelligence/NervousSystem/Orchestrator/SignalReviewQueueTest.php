<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\DB;
use Kanvas\NervousSystem\Orchestrator\Routing\Services\SignalReviewQueue;
use Tests\TestCase;

final class SignalReviewQueueTest extends TestCase
{
    public function testOnlyExplicitSyncRunsInsideDelivery(): void
    {
        config(['queue.default' => 'sync']);
        DB::connection('intelligence')->transaction(function (): void {
            SignalReviewQueue::defer(function (): void {
                dispatch(static fn () => config(['review.deferred' => true]));
                dispatch_sync(CallQueuedClosure::create(static fn () => config(['review.immediate' => true])));
                $this->assertTrue(config('review.immediate'));
            });
            $this->assertNull(config('review.deferred'));
        });
        $this->assertTrue(config('review.deferred'));
    }
}
