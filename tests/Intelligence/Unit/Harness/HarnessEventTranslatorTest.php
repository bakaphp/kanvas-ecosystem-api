<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\HarnessEventTranslator;
use Kanvas\Intelligence\Agents\Events\AgentChatActivityEvent;
use Kanvas\Intelligence\Agents\Helpers\AgentChatBroadcastChannel;
use Tests\TestCase;

/**
 * `fixtures/opencode-2.1.4/event-stream.txt` is a live `/api/event` capture of one turn ("run `ls`,
 * then say hi"), paths replaced; nothing in it is invented.
 */
class HarnessEventTranslatorTest extends TestCase
{
    private const string SESSION = 'ses_db334393bffetzZ8XbzP655JDN';

    public function testALiveTurnReadsAsTheToolItCalledTheNoteItWroteAndTheEnd(): void
    {
        $activities = new HarnessEventTranslator(self::SESSION)->feed($this->stream());

        $this->assertEquals([
            new HarnessActivity(HarnessActivity::TOOL, 'shell ls'),
            new HarnessActivity(HarnessActivity::NOTE, 'Hi there, how are you?'),
            new HarnessActivity(HarnessActivity::DONE, 'Finished'),
        ], $activities);
    }

    /**
     * SSH hands the stream over in pieces cut anywhere, mid-line included.
     */
    public function testAStreamSplitIntoSmallPiecesReadsTheSame(): void
    {
        $translator = new HarnessEventTranslator(self::SESSION);
        $activities = [];

        foreach (str_split($this->stream(), 37) as $piece) {
            $activities = [...$activities, ...$translator->feed($piece)];
        }

        $this->assertCount(3, $activities);
        $this->assertSame('shell ls', $activities[0]->text);
    }

    /**
     * The stream is the whole server's: another session's events are not this job's.
     */
    public function testAnotherSessionsEventsAreIgnored(): void
    {
        $this->assertSame([], new HarnessEventTranslator('ses_someone_else')->feed($this->stream()));
    }

    public function testTheEventIsBroadcastOnTheConversationsChatChannel(): void
    {
        $event = new AgentChatActivityEvent(
            'agent-chat-1-2-uuid',
            7,
            'uuid',
            42,
            HarnessActivity::NOTE,
            '155 comps found, exporting'
        );

        $this->assertSame('agent-chat-1-2-uuid', $event->broadcastOn()->name);
        $this->assertSame(AgentChatBroadcastChannel::ACTIVITY_EVENT, $event->broadcastAs());
        $this->assertSame(
            [
                'agent_id' => 7,
                'session_id' => 'uuid',
                'job_id' => 42,
                'kind' => 'note',
                'text' => '155 comps found, exporting',
            ],
            $event->broadcastWith()
        );
    }

    public function testAPermissionOrAQuestionAsksForAttentionAndIsNeverShown(): void
    {
        $translator = new HarnessEventTranslator('ses_1');

        foreach (['permission.asked', 'form.created'] as $type) {
            $activities = $translator->feed($this->line($type));

            $this->assertCount(1, $activities);
            $this->assertSame(HarnessActivity::ATTENTION, $activities[0]->kind);
        }
    }

    /**
     * The shape opencode 2.2.5 sent for a question, captured live: the session id sits under `form`,
     * and a filter on `data.sessionID` alone dropped every question as another session's.
     */
    public function testAQuestionNamesItsSessionInsideTheForm(): void
    {
        $event = 'data: ' . json_encode([
            'id' => 'evt_1',
            'type' => 'form.created',
            'location' => ['directory' => '/srv/kanvas/agents/1/worktrees/x'],
            'data' => ['form' => ['id' => 'frm_1', 'sessionID' => 'ses_1', 'title' => 'Questions']],
        ]) . "\n\n";

        $this->assertSame(HarnessActivity::ATTENTION, new HarnessEventTranslator('ses_1')->feed($event)[0]->kind);
        $this->assertSame([], new HarnessEventTranslator('ses_other')->feed($event));
    }

    public function testAFailedOrInterruptedTurnEndsTheStreamToo(): void
    {
        $translator = new HarnessEventTranslator('ses_1');

        foreach (['session.execution.failed', 'session.execution.interrupted'] as $type) {
            $this->assertSame(HarnessActivity::DONE, $translator->feed($this->line($type))[0]->kind);
        }
    }

    /**
     * Pushed batches arrive in separate requests: the tool named in one must still be named in the next.
     */
    public function testToolNamesCarryOverToTheNextBatch(): void
    {
        $first = new HarnessEventTranslator('ses_1');
        $first->feed($this->line('session.tool.input.started', ['id' => 'call_1', 'name' => 'bash']));

        $next = new HarnessEventTranslator('ses_1', $first->toolNames());
        $called = $this->line('session.tool.called', ['id' => 'call_1', 'input' => ['command' => 'npm test']]);
        $activities = $next->feed($called);

        $this->assertSame('bash npm test', $activities[0]->text);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function line(string $type, array $data = []): string
    {
        return 'data: ' . json_encode(['type' => $type, 'data' => ['sessionID' => 'ses_1', ...$data]]) . "\n\n";
    }

    private function stream(): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/opencode-2.1.4/event-stream.txt');
    }
}
