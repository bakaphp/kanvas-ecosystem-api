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
        $before = (int) Event::query()->max('id');
        new RecordSignalEventAction($this->receiver)->execute('triage', $signal, $signal->content);
        $payload = $this->eventAfter($before, 'triage')->payload;
        $this->assertSame('unassigned', $payload['reason']);
        foreach ([$signal->title, $signal->content, 'participant@example.test', $signal->metadata['summary']] as $private) {
            $this->assertStringNotContainsString($private, json_encode($payload));
        }
    }

    public function testEmptySignalIsAudited(): void
    {
        $before = (int) Event::query()->max('id');
        $result = new ProcessOrchestratorSignalJob($this->callFor($this->receiver, []))->execute();
        $this->assertSame('ignored', $result['status']);
        $this->assertSame('empty_content', $this->eventAfter($before, 'ignored')->payload['reason']);
    }

    private function eventAfter(int $id, string $event): Event
    {
        return Event::query()
            ->fromApp($this->receiver->app)
            ->fromCompany($this->receiver->company)
            ->where('event_type', 'orchestrator.signal.' . $event)
            ->where('id', '>', $id)
            ->sole();
    }
}
