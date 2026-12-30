<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\RecordSignalEventAction;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;

class SignalRoutingLedgerTest extends SignalReviewTestCase
{
    public function testOnlyControlledRoutingDataIsAudited(): void
    {
        $signal = $this->meetingSignal(['participant@example.test']);
        new RecordSignalEventAction($this->receiver)->execute('triage', $signal, $signal->content);
        $payload = Event::query()->where('event_type', 'orchestrator.signal.triage')->latest('id')->firstOrFail()->payload;
        $this->assertSame('unassigned', $payload['reason']);
        foreach ([$signal->title, $signal->content, 'participant@example.test', $signal->metadata['summary']] as $private) {
            $this->assertStringNotContainsString($private, json_encode($payload));
        }
    }

    public function testEmptySignalIsAudited(): void
    {
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, []))->execute();
        $this->assertSame('ignored', $result['status']);
        $event = Event::query()->where('event_type', 'orchestrator.signal.ignored')->latest('id')->firstOrFail();
        $this->assertSame('empty_content', $event->payload['reason']);
    }
}
