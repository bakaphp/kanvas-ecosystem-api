<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;

class SignalRoutingLedgerTest extends SignalReviewTestCase
{
    public function testHeldEventsContainOnlySafeReferences(): void
    {
        $this->attachInbox();
        $review = $this->hold();
        $events = Event::query()->where('event_type', 'orchestrator.signal.triage')
            ->where('payload->review_id', $review->getId())->get();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertSame($review->approval_message_id, $event->payload['approval_message_id']);
            foreach (['held text', 'private explanation', 'test@example.test', $this->signal->title] as $sensitive) {
                $this->assertStringNotContainsString($sensitive, json_encode($event->payload, JSON_THROW_ON_ERROR));
            }
        }
    }

    public function testEmptyOccurrenceIsAudited(): void
    {
        new ProcessOrchestratorSignalJob($this->callFor($this->receiver, []))->execute();
        $this->assertDatabaseHas('nervous_system_events', [
            'event_type' => 'orchestrator.signal.ignored',
            'payload->reason' => 'empty_or_filtered',
        ], 'intelligence');
    }
}
