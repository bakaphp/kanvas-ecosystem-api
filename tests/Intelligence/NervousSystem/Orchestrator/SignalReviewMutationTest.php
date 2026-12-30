<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use App\GraphQL\NervousSystem\Mutations\Orchestrator\SignalReviewMutation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\Social\Messages\Models\Message;

class SignalReviewMutationTest extends SignalReviewTestCase
{
    public function testClientCannotSubstituteHeldContent(): void
    {
        $this->attachInbox();
        $review = $this->hold();
        $item = $review->items->first();
        new SignalReviewMutation()->resolve(null, [
            'message_id' => $review->approval_message_id,
            'item_id' => $item->getId(),
            'project_id' => $this->project('Target')->getId(),
            'content' => 'Injected',
        ]);
        $body = Message::query()->findOrFail($item->refresh()->message_id)->contentText();
        $this->assertStringContainsString('First held text', $body);
        $this->assertStringNotContainsString('Injected', $body);
    }

    public function testCrossCompanyProjectLeavesItemHeld(): void
    {
        $this->attachInbox();
        $review = $this->hold();
        $item = $review->items->first();
        $target = $this->project('Other', true);
        $this->expectException(ModelNotFoundException::class);

        try {
            new SignalReviewMutation()->resolve(null, [
                'message_id' => $review->approval_message_id,
                'item_id' => $item->getId(),
                'project_id' => $target->getId(),
                'companies_id' => $target->companies_id,
            ]);
        } finally {
            $this->assertNull($item->refresh()->message_id);
        }
    }
}
