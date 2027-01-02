<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use App\GraphQL\NervousSystem\Mutations\Orchestrator\SignalReviewMutation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\Social\Messages\Models\Message;

class SignalReviewMutationTest extends SignalReviewTestCase
{
    public function testDestinationMustBelongToTheActingCompany(): void
    {
        $this->provision();
        $review = $this->hold();
        $item = $review->items()->sole();
        $other = $this->makeProject(
            $this->receiver->app,
            $this->freshCompany(),
            $this->testUser(),
            'Other destination',
        );
        $args = ['id' => $review->approval_message_id, 'external_id' => $item->external_id];
        $mutation = new SignalReviewMutation();

        try {
            $mutation->resolve(null, $args + ['project_id' => $other->getId()]);
            $this->fail('Foreign project accepted.');
        } catch (ModelNotFoundException) {
            $this->assertSame('failed', $item->refresh()->status->value);
        }
        $target = $this->project('Local destination');
        $mutation->resolve(null, $args + ['project_id' => $target->getId(), 'content' => 'Replacement']);
        $message = Message::query()->findOrFail($item->refresh()->resolved_message_id);
        $this->assertStringContainsString('Exact text.', $message->contentText());
        $this->assertStringNotContainsString('Replacement', $message->contentText());
    }
}
