<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\NervousSystem\Orchestrator\Routing\Jobs\RetrySignalTriageJob;
use Kanvas\NervousSystem\Orchestrator\Routing\Notifications\SignalTriageRecoveryFailedNotification;

class RetrySignalTriageJobTest extends SignalReviewTestCase
{
    public function testRetryAfterRepairUsesStoredSegmentsAndDoesNotRepeat(): void
    {
        $review = $this->hold();
        $this->attachInbox();
        $job = Bus::dispatched(RetrySignalTriageJob::class)->sole();
        $this->assertStringNotContainsString('held text', serialize($job));
        $job->handle();
        $message = $review->refresh()->approval_message_id;
        $this->assertNotNull($message);
        $this->assertSame($review->apps_id, app(Apps::class)->getId());
        $job->handle();
        $this->assertSame($message, $review->refresh()->approval_message_id);
        $this->assertSame('First held text', $review->items->first()->held['content']);
    }

    public function testExhaustionNotifiesOnlyTheOwnerOnceAndRetainsWork(): void
    {
        $review = $this->hold();
        foreach ([1, 5, 15, 60, 240] as $index => $minutes) {
            $job = Bus::dispatched(RetrySignalTriageJob::class)->last();
            $this->assertSame($index + 1, $job->attempt);
            $this->assertEqualsWithDelta($minutes, now()->diffInMinutes($job->delay), 0.2);
            $job->handle();
        }
        $job->handle();
        $this->assertSame('escalation_pending', $review->refresh()->status);
        $this->assertCount(2, $review->items);
        $this->assertNull($review->next_retry_at);
        $owner = $review->company->user;
        $notice = Notification::sent($owner, SignalTriageRecoveryFailedNotification::class)->sole();
        $this->assertStringContainsString('#' . $review->getId(), $notice->getEmailContent());
        $this->assertStringNotContainsString('test@example.test', $notice->message());
        $this->assertStringNotContainsString($this->signal->content, $notice->getEmailContent());
        Bus::assertDispatchedTimes(RetrySignalTriageJob::class, 5);
    }
}
