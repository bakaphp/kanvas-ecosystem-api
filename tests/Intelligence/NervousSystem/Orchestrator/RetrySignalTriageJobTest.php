<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\NervousSystem\Orchestrator\Routing\Jobs\RetrySignalTriageJob;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Routing\Notifications\SignalTriageRecoveryFailedNotification;
use Kanvas\Social\Messages\Models\Message;

class RetrySignalTriageJobTest extends SignalReviewTestCase
{
    private function retry(SignalReview $review, int $attempt): void
    {
        new RetrySignalTriageJob(
            $review->apps_id,
            $review->companies_id,
            $review->getId(),
            $attempt,
        )->handle();
    }

    public function testRecoveryReplaysOnlyOnce(): void
    {
        $review = $this->hold();
        $this->assertSame('escalation_pending', $review->state);
        Queue::assertPushed(RetrySignalTriageJob::class);
        $inbox = $this->provision();
        $this->retry($review, 1);
        $this->retry($review, 1);
        $this->assertSame('pending', $review->refresh()->state);
        $this->assertSame(' Exact text. ', $review->items()->sole()->content);
        $this->assertSame(1, $inbox->defaultChannel->messages()->count());
        $message = Message::query()->findOrFail($review->approval_message_id);
        $this->assertSame(1, $message->files()->count());
        $this->assertNotNull($message->pendingApproval());
    }

    public function testExhaustionNotifiesTheOwnerOnceAndKeepsWork(): void
    {
        $review = $this->hold();
        foreach ([1, 5, 15, 60, 240] as $index => $minutes) {
            $this->assertSame($minutes, (int) round(now()->diffInMinutes($review->refresh()->next_retry_at)));
            $this->retry($review, $index + 1);
        }
        $this->retry($review, 5);
        Notification::assertSentToTimes($this->receiver->company->user, SignalTriageRecoveryFailedNotification::class, 1);
        $this->assertSame('escalation_failed', $review->refresh()->state);
        $this->assertSame(' Exact text. ', $review->items()->sole()->content);
    }
}
