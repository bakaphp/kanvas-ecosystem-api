<?php

declare(strict_types=1);

namespace Tests\Workflow\Unit;

use Kanvas\Connectors\VinSolution\Workflow\PushPeopleActivity;
use ReflectionClass;
use Tests\TestCase;

final class ActivityRetryWindowTest extends TestCase
{
    public function testAnActivityOrphanedByAKilledWorkerCanStillRunWhenItComesBack(): void
    {
        $activity = new ReflectionClass(PushPeopleActivity::class)->newInstanceWithoutConstructor();
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        $this->assertGreaterThan(
            now()->addSeconds($retryAfter)->getTimestamp(),
            $activity->retryUntil()->getTimestamp()
        );
    }
}
