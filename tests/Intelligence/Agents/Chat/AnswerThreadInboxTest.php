<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\AnswerThreadInboxAction;
use Kanvas\Intelligence\Agents\Jobs\AnswerThreadInboxJob;
use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Workflow\WorkflowStatus;
use RuntimeException;
use Tests\Stubs\Intelligence\RecordingThreadInboxHandler;
use Tests\TestCase;

final class AnswerThreadInboxTest extends TestCase
{
    private const int AGENT_ID = 987654;

    private AgentThreadInboxService $inbox;

    protected function setUp(): void
    {
        parent::setUp();

        // Delays are what is under test, and the sync driver has none.
        config(['queue.default' => 'redis']);
        Queue::fake();

        $this->inbox = new AgentThreadInboxService(Str::uuid()->toString(), self::AGENT_ID);
        RecordingThreadInboxHandler::$turns = [];
        RecordingThreadInboxHandler::$during = null;
        RecordingThreadInboxHandler::$cannotRead = false;
    }

    public function testAMessageTheRunningTurnCannotReadWaitsForTheNextOne(): void
    {
        $this->push('do the first thing');
        RecordingThreadInboxHandler::$during = function (bool $yields, RunningTurnInboxService $inbox): void {
            $this->push('use the other logo');
            RecordingThreadInboxHandler::$cannotRead = true;
            $inbox->takeWaiting();
        };

        try {
            $this->answer();
            $this->fail('The failed read must end the turn');
        } catch (RuntimeException $e) {
            $this->assertSame('The database is away', $e->getMessage());
        }

        RecordingThreadInboxHandler::$during = null;
        $this->runQueuedJob();

        $this->assertSame([['do the first thing'], ['use the other logo']], RecordingThreadInboxHandler::$turns);
    }

    public function testMessagesSentDuringATurnAreAnsweredTogetherByTheNextOne(): void
    {
        $this->push('do the first thing');
        RecordingThreadInboxHandler::$during = function (): void {
            RecordingThreadInboxHandler::$during = null;
            $this->push('use the other logo');
            $this->assertNull($this->answer(), 'A second turn must not start beside the running one');
            $this->push('and make it blue');
            $this->assertNull($this->answer());
        };

        $this->assertSame(['turn' => 1], $this->answer());
        Queue::assertPushed(AnswerThreadInboxJob::class, fn (AnswerThreadInboxJob $job): bool => $job->delay === null);

        $this->runQueuedJob();

        $this->assertSame(
            [['do the first thing'], ['use the other logo', 'and make it blue']],
            RecordingThreadInboxHandler::$turns
        );
        $this->assertTrue($this->inbox->isEmpty());
    }

    public function testTwoPeopleNeverShareATurn(): void
    {
        $this->push('from Ana', 'ana');
        $this->push('from Luis', 'luis');
        $this->push('more from Ana', 'ana');

        $this->answer();
        $this->runQueuedJob();

        $this->assertSame([['from Ana', 'more from Ana'], ['from Luis']], RecordingThreadInboxHandler::$turns);
    }

    public function testManyMessagesDuringOneTurnQueueASingleLaterCheck(): void
    {
        $hold = $this->inbox->hold();

        foreach (['one', 'two', 'three'] as $text) {
            $this->push($text);
            $this->answer();
        }

        Queue::assertPushed(AnswerThreadInboxJob::class, 1);
        Queue::assertPushed(AnswerThreadInboxJob::class, fn (AnswerThreadInboxJob $job): bool => $job->delay > 0);

        // The holder's worker died: its hold runs out, and the check answers what it left.
        $hold?->release();
        $this->runQueuedJob();

        $this->assertSame([['one', 'two', 'three']], RecordingThreadInboxHandler::$turns);
    }

    public function testATurnRunningOutsideTheInboxSendsTheMessageBackToWaitInOrder(): void
    {
        $this->push('first');
        $this->push('second');
        RecordingThreadInboxHandler::$during = fn () => throw $this->threadBusy();

        $this->assertNull($this->answer());
        Queue::assertPushed(AnswerThreadInboxJob::class, fn (AnswerThreadInboxJob $job): bool => $job->delay > 0);

        RecordingThreadInboxHandler::$during = null;
        $this->push('third');
        $this->answer();

        $this->assertSame(['first', 'second', 'third'], RecordingThreadInboxHandler::$turns[1]);
    }

    public function testAMessageThatWaitedTooLongStopsGivingWay(): void
    {
        $this->push('first');
        $entries = $this->inbox->takeNext();
        $entries[0]['queued_at'] = time() - 3600;
        $this->inbox->putBack($entries);
        $yielded = null;
        RecordingThreadInboxHandler::$during = function (bool $yields) use (&$yielded): void {
            $yielded = $yields;

            throw $this->threadBusy();
        };

        try {
            $this->answer();
            $this->fail('A thread that never settles must surface as an error');
        } catch (RunInFlightException) {
            $this->assertFalse($yielded);
            $this->assertTrue($this->inbox->isEmpty());
        }
    }

    public function testAFailedTurnFreesTheThreadAndTheRestIsStillAnswered(): void
    {
        $this->push('this one breaks', 'ana');
        $this->push('this one is fine', 'luis');
        RecordingThreadInboxHandler::$during = fn () => throw new RuntimeException('boom');

        try {
            $this->answer();
            $this->fail('The failure must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        RecordingThreadInboxHandler::$during = null;
        $this->runQueuedJob();

        $this->assertSame(['this one is fine'], RecordingThreadInboxHandler::$turns[1]);
    }

    public function testALateHolderCannotFreeSomeoneElsesHold(): void
    {
        $late = $this->inbox->hold();
        Redis::connection()->del('kanvas:agent-thread:hold:' . self::AGENT_ID . ':' . $this->inbox->threadId);
        $this->assertNotNull($this->inbox->hold());

        $late?->release();

        $this->assertNull($this->inbox->hold());
    }

    private function push(string $text, string $group = 'ana'): void
    {
        $this->inbox->push($group, ['text' => $text]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function answer(): ?array
    {
        return new AnswerThreadInboxAction(
            app(Apps::class),
            $this->inbox,
            RecordingThreadInboxHandler::class
        )->execute();
    }

    private function runQueuedJob(): void
    {
        $job = Queue::pushed(AnswerThreadInboxJob::class)->last();
        $this->assertInstanceOf(AnswerThreadInboxJob::class, $job);
        $this->assertSame('agent-chat', $job->queue);

        $job->handle();
    }

    private function threadBusy(): RunInFlightException
    {
        return new RunInFlightException(
            workflowId: $this->inbox->threadId,
            runId: 'run-1',
            status: WorkflowStatus::Running,
            executionAttempt: 1,
            leaseExpiresAt: time() + 600,
        );
    }
}
