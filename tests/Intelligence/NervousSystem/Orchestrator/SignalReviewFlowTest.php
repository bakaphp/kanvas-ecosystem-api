<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Actions\RejectAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use PHPUnit\Framework\Attributes\TestWith;

class SignalReviewFlowTest extends SignalReviewTestCase
{
    public function testOnlyTheLastDeliverySettlesTheRequest(): void
    {
        $this->attachInbox();
        $review = $this->hold();
        [$first, $second] = $review->items;
        $project = $this->project('Destination');
        $action = new ResolveSignalReviewItemAction($review, auth()->user());
        $message = $action->execute($first->getId(), $project->getId());
        $this->assertTrue($message->isLocked());
        $this->assertNotNull($message->pendingApproval());
        $this->assertNull($second->refresh()->resolved_at);
        $firstMessage = $first->refresh()->message_id;
        $this->assertNotNull($firstMessage);
        $action->execute($first->getId(), $project->getId());
        $this->assertSame($firstMessage, $first->refresh()->message_id);
        $message = $action->execute($second->getId(), $project->getId());
        $this->assertSame(MessageApproval::STATUS_APPROVED, MessageApproval::status($message));
        $this->assertNull($message->pendingApproval());
        $this->assertNotSame($firstMessage, $second->refresh()->message_id);
    }

    public function testFailedFinalDeliveryLeavesBothTheItemAndInboxCardUnassigned(): void
    {
        $this->attachInbox();
        $review = $this->hold();
        [$first, $second] = $review->items;
        $target = $this->project('Available');
        $broken = $this->project('Unavailable');
        $broken->default_channel_id = $target->default_channel_id;
        $broken->saveQuietly();
        $action = new ResolveSignalReviewItemAction($review, auth()->user());
        $message = $action->execute($first->getId(), $target->getId());

        try {
            $action->execute($second->getId(), $broken->getId());
            $this->fail('Delivery to a mismatched project channel succeeded.');
        } catch (ValidationException) {
            $this->assertNotNull($first->refresh()->message_id);
            $this->assertNull($second->refresh()->destination_id);
            $this->assertNotNull($message->refresh()->pendingApproval());
            $this->assertNull(MessageApproval::context($message)['items'][1]['destination_id']);
        }

        $this->assertNull($action->execute($second->getId(), $target->getId())->pendingApproval());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testGenericDecisionCannotCloseHeldWork(bool $approve): void
    {
        $this->attachInbox();
        $review = $this->hold();
        $message = Message::query()->findOrFail($review->approval_message_id);
        $action = $approve ? ApproveAction::class : RejectAction::class;

        try {
            new $action($message->pendingApproval(), auth()->user())->execute();
            $this->fail('Generic decision accepted.');
        } catch (ValidationException) {
            $this->assertNotNull($message->refresh()->pendingApproval());
            $this->assertTrue($message->isLocked());
            $this->assertCount(2, $review->items);
        }
    }
}
