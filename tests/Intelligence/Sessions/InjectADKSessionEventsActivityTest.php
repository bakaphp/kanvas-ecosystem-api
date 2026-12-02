<?php

declare(strict_types=1);

namespace Tests\Intelligence\Sessions;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Sessions\Activities\InjectADKSessionEventsActivity;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\TestCase;

final class InjectADKSessionEventsActivityTest extends TestCase
{
    public function testARuleStillNamingTheRetiredStepRunsItAsANoOp(): void
    {
        $activity = new InjectADKSessionEventsActivity(
            index: 0,
            now: now()->toDateTimeString(),
            storedWorkflow: new StoredWorkflow(),
            arguments: [],
        );

        $this->assertSame([], $activity->execute(new Channel(), app(Apps::class), ['message' => null]));
    }
}
