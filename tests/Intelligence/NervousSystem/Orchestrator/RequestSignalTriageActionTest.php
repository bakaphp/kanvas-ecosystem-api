<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Support\Facades\Bus;
use Kanvas\NervousSystem\Orchestrator\Routing\Jobs\RetrySignalTriageJob;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;

class RequestSignalTriageActionTest extends SignalReviewTestCase
{
    public function testMissingInboxRetainsExactItemsWithoutCreatingAProject(): void
    {
        $before = Project::query()->count();
        $review = $this->hold();
        $this->assertSame('escalation_pending', $review->status);
        $this->assertSame($before, Project::query()->count());
        $this->assertSame($this->signal->content, $review->signal()->content);
        $this->assertSame('Second held text', $review->items->last()->held['content']);
        $this->assertStringNotContainsString($this->signal->content, $review->getRawOriginal('original'));
        Bus::assertDispatchedTimes(RetrySignalTriageJob::class, 1);
    }

    public function testExistingApprovalIsReconciledWhenReviewReferencesWereNotSaved(): void
    {
        $this->attachInbox();
        $first = $this->hold();
        $this->assertSame('open', $first->status);
        $message = Message::query()->findOrFail($first->approval_message_id);
        $this->assertSame($first->approval_request_id, $message->pendingApproval()->getId());
        $first->update(['approval_message_id' => null, 'approval_request_id' => null, 'status' => 'escalation_pending']);
        $again = $this->hold();
        $this->assertSame($first->getId(), $again->getId());
        $this->assertSame($message->getId(), $again->approval_message_id);
        $this->assertCount(2, $again->items);
        $this->assertCount(1, $message->files);
    }
}
