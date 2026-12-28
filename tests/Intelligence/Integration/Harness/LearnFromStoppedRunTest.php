<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Services\CodingPolicy;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\CodingRepositoryMemory;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\HttpHarnessTransport;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\TestCase;
use Tests\Traits\MakesPlans;

final class LearnFromStoppedRunTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;
    use MakesPlans;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    private const int PAST_THE_LIMIT = 100000;
    private const string LESSON = 'The full test suite never finishes here, run one file at a time';

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Notification::fake();
        Sleep::fake();
    }

    public function testARunStoppedAtItsLimitLeavesWhatHeldItUp(): void
    {
        $session = $this->job();

        $calls = $this->pollPastTheLimit($session);

        $this->assertSame(['interrupt', 'prompt', 'interrupt'], $calls);
        $this->assertSame([self::LESSON], $this->lessonsOf($session));
        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $session->refresh()->status);
        $this->assertNull($session->handoff, 'A stopped run has no report of finished work.');
        $this->assertSame(1250, $session->input_tokens, 'The answer is paid for too.');
    }

    #[TestWith([['repo_slug' => null]])]
    #[TestWith([['input_tokens' => 0]])]
    #[TestWith([['attended_session_id' => 1]])]
    public function testARunWithNothingToTeachIsNotAsked(array $attributes): void
    {
        $session = $this->job($attributes);

        $this->assertNotContains('prompt', $this->pollPastTheLimit($session));
        $this->assertFalse($session->refresh()->isLive());
    }

    public function testARunThatCannotBeAskedStillEnds(): void
    {
        $session = $this->job();

        $this->pollPastTheLimit($session, onPrompt: fn () => throw new RuntimeException('The runtime went away'));

        $this->assertSame([], $this->lessonsOf($session));
        $this->assertSame(HarnessStatusEnum::CANCELLED->value, $session->refresh()->status);
        $this->assertStringContainsString('time limit', (string) $session->error_message);
    }

    public function testAJobCancelledWhileItAnswersIsNotClosedTwice(): void
    {
        $session = $this->job();

        $calls = $this->pollPastTheLimit($session, onPrompt: fn () => AgentTaskSession::query()
            ->whereKey($session->getId())
            ->update(['status' => HarnessStatusEnum::CANCELLED->value, 'error_message' => 'Stopped by a person']));

        $this->assertSame(['interrupt', 'prompt', 'interrupt'], $calls);
        $this->assertSame([], $this->lessonsOf($session));
        $this->assertSame('Stopped by a person', $session->refresh()->error_message);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function job(array $attributes = []): AgentTaskSession
    {
        [, , $session] = $this->delegatedCodingJob(attributes: [
            'endpoint' => 'http://127.0.0.1:4096',
            'external_session_id' => 'ses_1',
            'session_data_path' => '/srv/worktrees/fix-login',
            'repo_slug' => 'acme/lessons-' . uniqid(),
            'input_tokens' => 1200,
            ...$attributes,
        ]);

        return $session;
    }

    /**
     * @return list<string> the stops and questions the runtime was sent, in order
     */
    private function pollPastTheLimit(AgentTaskSession $session, ?Closure $onPrompt = null): array
    {
        $runtime = $this->runtime($session->input_tokens, $onPrompt);
        $this->app->bind(HttpHarnessTransport::class, fn (): HarnessTransport => $runtime);

        new PollHarnessSessionJob(app(Apps::class), $session->getId(), self::PAST_THE_LIMIT)->handle();

        return $runtime->calls;
    }

    /** An opencode server whose running turn closes when it is stopped, and that answers what it is asked. */
    private function runtime(int $tokens, ?Closure $onPrompt): HarnessTransport
    {
        $answer = (string) json_encode(['gotchas' => [self::LESSON]]);

        return new class ($answer, $tokens, $onPrompt) implements HarnessTransport {
            /** @var list<string> */
            public array $calls = [];

            /** @var list<array<string, mixed>> */
            private array $messages;

            private int $clock;

            public function __construct(
                private readonly string $answer,
                int $tokens,
                private readonly ?Closure $onPrompt,
            ) {
                $this->clock = now()->getTimestampMs();
                $this->messages = [$this->said('Running the whole suite', ['input' => $tokens, 'output' => 0])];
            }

            #[Override]
            public function request(
                string $method,
                string $path,
                ?array $body = null,
                int $timeout = 30
            ): array {
                $route = basename((string) parse_url($path, PHP_URL_PATH));

                if (in_array($route, ['interrupt', 'prompt'], true)) {
                    $this->calls[] = $route;
                }

                if ($route === 'interrupt' && count($this->calls) === 1) {
                    $this->messages[] = $this->said("```json\n{\"gotchas\": [\"An example the cut turn was writing\"]}\n```");
                    $this->messages[] = $this->idle('interrupted');
                }

                if ($route === 'prompt') {
                    ($this->onPrompt ?? static fn (): null => null)();
                    $asked = ($body['text'] ?? null) === CodingPolicy::STOPPED_RUN_REQUEST;
                    $this->messages[] = $this->said($asked ? $this->answer : 'What?', ['input' => 50]);
                    $this->messages[] = $this->idle('succeeded');
                }

                return $route === 'message' ? ['data' => $this->messages] : ['data' => []];
            }

            /**
             * @param array<string, int> $tokens
             * @return array<string, mixed>
             */
            private function said(string $text, array $tokens = []): array
            {
                return [
                    'type' => 'assistant',
                    'time' => ['created' => ++$this->clock],
                    'content' => [['type' => 'text', 'text' => $text]],
                    'tokens' => $tokens,
                ];
            }

            /**
             * @return array<string, mixed>
             */
            private function idle(string $outcome): array
            {
                return ['type' => 'idle', 'outcome' => $outcome, 'time' => ['created' => ++$this->clock]];
            }
        };
    }

    /**
     * @return list<string>
     */
    private function lessonsOf(AgentTaskSession $session): array
    {
        return CodingRepositoryMemory::query()->where('repo_slug', $session->repo_slug)->pluck('content')->all();
    }
}
