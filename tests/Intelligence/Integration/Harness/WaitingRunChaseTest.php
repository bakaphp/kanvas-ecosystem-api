<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ChaseWaitingRunAction;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessQuestion;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\NervousSystem\Plan\Enums\TaskStatusEnum;
use Kanvas\NervousSystem\Plan\Jobs\WakeAgentForPlanJob;
use Kanvas\Social\Messages\Models\Message;
use Override;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\TestCase;

/**
 * A question nobody answers used to hold a coding run forever: announced once on the board, the agent
 * never woken, nobody reminded. It is now chased like a teammate would chase it, then put down.
 */
final class WaitingRunChaseTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string QUESTION = 'Which database should the import use?';

    #[Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testTheFirstSightOfAQuestionWakesThePlanAgentOnceAndAsksWhereTheWorkWasAsked(): void
    {
        Bus::fake([WakeAgentForPlanJob::class]);
        Notification::fake();
        [$run, $channel] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_ANSWER);

        new AbsorbHarnessTickAction($run, $this->waiting('frm_1'))->execute();
        new AbsorbHarnessTickAction($run->refresh(), $this->waiting('frm_1'))->execute();

        Bus::assertDispatchedTimes(WakeAgentForPlanJob::class, 1);
        Bus::assertDispatched(
            WakeAgentForPlanJob::class,
            fn (WakeAgentForPlanJob $job): bool => $job->reason === WakeAgentForPlanJob::REASON_RUN_WAITING
                && str_contains((string) $job->userMessage, self::QUESTION)
                && str_contains((string) $job->userMessage, 'frm_1'),
        );
        $this->assertCount(1, $this->saidIn($channel, self::QUESTION));
    }

    public function testAnUnansweredQuestionIsRemindedThenEscalatedThenStoppedWithTheTaskBlocked(): void
    {
        Bus::fake([WakeAgentForPlanJob::class]);
        Notification::fake();
        [$run, $channel] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_ANSWER, runCompany: $this->companyWithoutHours());
        $start = Carbon::parse('2026-12-14 10:00:00');

        $this->at($start, fn () => new AbsorbHarnessTickAction($run, $this->waiting('frm_1'))->execute());

        // Every ten minutes, the longest gap the clock counts in full (the poller ticks every minute).
        $stopped = false;
        for ($minute = 10; $minute <= 250 && ! $stopped; $minute += 10) {
            $stopped = $this->at($start->copy()->addMinutes($minute), fn (): bool => $this->chase($run));

            if ($minute === 10) {
                $this->assertCount(0, $this->saidIn($channel, 'Still waiting on you'), 'Not before 15 minutes.');
            }
            if ($minute === 20) {
                $this->assertCount(1, $this->saidIn($channel, 'Still waiting on you'));
                $this->assertCount(0, $this->onTheBoard($run, 'Nobody has answered this coding job'));
            }
            if ($minute === 60) {
                $this->assertCount(1, $this->onTheBoard($run, 'Nobody has answered this coding job'));
            }
        }

        $this->assertTrue($stopped, 'Stopped once 240 open minutes went unanswered.');
        $this->assertSame(240, $minute - 10);
        $run->refresh();
        $this->assertSame(HarnessStatusEnum::FAILED->value, $run->status);
        $this->assertStringContainsString('Nobody answered its question', (string) $run->error_message);
        $this->assertStringContainsString(self::QUESTION, (string) $run->error_message);
        $this->assertSame(TaskStatusEnum::BLOCKED->value, $run->task->refresh()->status);
        $this->assertNull($run->get(ChaseWaitingRunAction::STATE));
        $this->assertCount(1, $this->saidIn($channel, 'Still waiting on you'), 'Each step is said once.');
        $this->assertCount(1, $this->onTheBoard($run, 'Nobody has answered this coding job'));
    }

    public function testAnAnsweredQuestionIsNoLongerChased(): void
    {
        Bus::fake([WakeAgentForPlanJob::class]);
        Notification::fake();
        [$run] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_ANSWER);

        new AbsorbHarnessTickAction($run, $this->waiting('frm_1'))->execute();
        $this->assertNotNull($run->refresh()->get(ChaseWaitingRunAction::STATE));

        new AbsorbHarnessTickAction($run->refresh(), new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(),
        ))->execute();

        $this->assertNull($run->refresh()->get(ChaseWaitingRunAction::STATE));
    }

    public function testTheClockStopsWhileTheCompanyIsClosed(): void
    {
        Bus::fake([WakeAgentForPlanJob::class]);
        Notification::fake();
        $company = $this->companyWithoutHours();
        $company->set(ConfigurationEnum::WORKING_HOURS->value, ['opens_at_local' => '09:00', 'closes_at_local' => '17:00']);
        $company->set(
            ConfigurationEnum::WORKING_DAYS->value,
            ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
        );
        [$run, $channel] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_ANSWER, runCompany: $company);

        $this->at(Carbon::parse('2026-12-14 16:45:00'), fn () => new AbsorbHarnessTickAction($run, $this->waiting('frm_1'))->execute());

        foreach (['2026-12-14 16:52:00', '2026-12-14 16:59:00', '2026-12-14 17:05:00', '2026-12-15 08:59:00'] as $at) {
            $this->at(Carbon::parse($at), fn (): bool => $this->chase($run));
        }

        $this->assertCount(0, $this->saidIn($channel, 'Still waiting on you'), '14 open minutes, then closed all night.');

        $this->at(Carbon::parse('2026-12-15 09:01:00'), fn (): bool => $this->chase($run));

        $this->assertCount(1, $this->saidIn($channel, 'Still waiting on you'), 'The 15th open minute is the next morning.');
    }

    public function testAChatIsNotChasedBecauseThePersonIsInIt(): void
    {
        [$run] = $this->codingJobInAConversation(HarnessStatusEnum::AWAITING_ANSWER);
        $run->chat_session_id = random_int(900000, 999999);

        $this->assertFalse(ChaseWaitingRunAction::appliesTo($run));
    }

    private function companyWithoutHours(): Companies
    {
        $company = Companies::factory()->create(['users_id' => Auth::id(), 'is_active' => 1, 'timezone' => 'UTC']);
        $company->associateApp(app(Apps::class));

        return $company;
    }

    private function waiting(string $id): HarnessTick
    {
        return new HarnessTick(
            status: HarnessStatusEnum::AWAITING_ANSWER,
            usage: new HarnessUsage(),
            questions: [new HarnessQuestion($id, self::QUESTION)],
        );
    }

    private function chase(AgentTaskSession $run): bool
    {
        $run->refresh();

        return $run->isLive() && new ChaseWaitingRunAction($run, $this->waiting('frm_1'))->execute();
    }

    private function at(Carbon $when, callable $do): mixed
    {
        Carbon::setTestNow($when);

        return $do();
    }

    /**
     * @return list<string>
     */
    private function onTheBoard(AgentTaskSession $run, string $needle): array
    {
        return $this->contents(
            Message::query()->whereIn('id', $run->plan->socialChannels->flatMap->messages->pluck('id'))->get(),
            $needle,
        );
    }

    /**
     * @param iterable<Message> $messages
     * @return list<string>
     */
    private function contents(iterable $messages, string $needle): array
    {
        $found = [];

        foreach ($messages as $message) {
            $content = (string) ($message->message['content'] ?? '');

            if (str_contains($content, $needle)) {
                $found[] = $content;
            }
        }

        return $found;
    }
}
