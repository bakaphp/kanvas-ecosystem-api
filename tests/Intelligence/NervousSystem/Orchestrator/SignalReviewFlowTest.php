<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Actions\RejectAction;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\Social\Messages\Approvals\AgentMessageApprovalHandler;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Laravel\Ai\StructuredAnonymousAgent;
use RuntimeException;

class SignalReviewFlowTest extends SignalReviewTestCase
{
    public function testIndependentFailuresDoNotPreventCoalescedDelivery(): void
    {
        $this->provision();
        $healthy = $this->project('Available');
        $broken = $this->project('Unavailable');
        $broken->default_channel_id = 0;
        $broken->saveQuietly();
        $payload = $this->meetingPayload([]);
        $payload['transcript']['speaker_blocks'][0]['words'] = str_repeat('Meeting topic. ', 150);
        StructuredRead::fake([['segments' => array_map(
            fn (int $n): array => ['title' => "Topic $n", 'content' => "Content $n"],
            range(1, 6),
        )]]);
        $index = 0;
        StructuredAnonymousAgent::fake(function () use (&$index, $healthy, $broken): array {
            $key = match (++$index) {
                1 => throw new RuntimeException('Classification unavailable'),
                2, 3 => 'project:' . $broken->getId(),
                4, 5 => 'project:' . $healthy->getId(),
                default => 'none',
            };

            return ['candidate' => $key, 'confidence' => 0.9, 'reason' => 'Test'];
        });
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, $payload))->execute();
        $this->assertSame('fan_out', $result['status']);
        [$forward, $held] = $result['results'];
        $this->assertSame('routed', $forward['status']);
        $this->assertCount(2, $forward['segment_messages']);
        $this->assertCount(1, array_unique($forward['segment_messages']));
        $review = SignalReview::query()->findOrFail($held['review_id']);
        $this->assertSame([1, 2, 3, 6], $review->items()->pluck('segment_index')->all());
        $this->assertSame(['classification_failed', 'ingest_failed', 'ingest_failed', 'unmatched'], $review->items()->pluck('reason_code')->all());
        $this->assertSame($review->filesystem_id, $healthy->defaultChannel->messages()->sole()->files()->sole()->getId());
    }

    public function testOnlyLastIndependentDecisionSettlesApproval(): void
    {
        $this->provision();
        $target = $this->project('Destination');
        $review = $this->hold($target);
        $message = Message::query()->findOrFail($review->approval_message_id);
        $resolve = new ResolveSignalReviewItemAction($message, $this->testUser());
        [$first, $second] = $review->items()->get();
        $resolve->execute($first->external_id, $target->getId());
        $resolve->execute($first->external_id, $target->getId());
        $this->assertSame(1, $target->defaultChannel->messages()->count());
        $this->assertTrue($message->isLocked());
        $this->assertSame(['resolved', 'approval'], array_column(MessageApproval::context($message)['items'], 'status'));
        $resolve->execute($second->external_id);
        $this->assertFalse($message->isLocked());
        $this->assertSame('resolved', $review->refresh()->state);
        $this->assertSame(2, $target->defaultChannel->messages()->count());
        foreach ($review->items as $item) {
            $delivered = Message::query()->findOrFail($item->resolved_message_id);
            $this->assertSame($review->filesystem_id, $delivered->files()->sole()->getId());
        }
    }

    public function testFinalApprovalHandlerErrorLeavesReviewPending(): void
    {
        $this->provision();
        $target = $this->project('Destination');
        $review = $this->hold();
        $message = Message::getByIdFromCompanyApp($review->approval_message_id, $review->company, $review->app);
        $this->partialMock(AgentMessageApprovalHandler::class)
            ->shouldReceive('handle')->once()->andReturn(['handler_error' => 'Final approval failed.']);

        try {
            new ResolveSignalReviewItemAction($message, $this->testUser())
                ->execute($review->items()->sole()->external_id, $target->getId());
            $this->fail('The final approval error was ignored.');
        } catch (ValidationException $e) {
            $this->assertSame('Final approval failed.', $e->getMessage());
        }

        $this->assertSame('pending', $review->refresh()->state);
        $this->assertTrue($message->refresh()->isLocked());
    }

    public function testGenericDecisionsCannotCloseAnUnresolvedReview(): void
    {
        $this->provision();
        $message = Message::query()->findOrFail($this->hold()->approval_message_id);
        $request = $message->pendingApproval();
        foreach ([ApproveAction::class, RejectAction::class] as $action) {
            try {
                new $action($request, $this->testUser())->execute();
                $this->fail('Decision should have been blocked.');
            } catch (ValidationException) {
                $this->assertSame($request->getId(), $message->refresh()->pendingApproval()->getId());
                $this->assertTrue($message->isLocked());
            }
        }
    }
}
