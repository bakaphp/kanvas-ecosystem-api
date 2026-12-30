<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RequestSignalTriageAction;
use Kanvas\Social\Messages\Models\Message;

class RequestSignalTriageActionTest extends SignalReviewTestCase
{
    public function testLostApprovalReferencesAreRecoveredWithoutPostingTwice(): void
    {
        $inbox = $this->provision();
        $review = $this->hold();
        $message = Message::getByIdFromCompanyApp(
            $review->approval_message_id,
            $this->receiver->company,
            $this->receiver->app,
        );
        $message->channels()->detach($inbox->default_channel_id);
        $this->assertFalse($inbox->defaultChannel->messages()->exists());
        $review->update(['approval_message_id' => null, 'approval_request_id' => null]);
        $result = new RequestSignalTriageAction($this->receiver)->resume($review);
        $this->assertSame('triage', $result['status']);
        $this->assertSame($message->getId(), $result['approval_message_id']);
        $this->assertSame($message->pendingApproval()->getId(), $review->refresh()->approval_request_id);
        $this->assertSame(1, $inbox->defaultChannel->messages()->count());
        $this->assertSame(1, $message->files()->count());
    }
}
