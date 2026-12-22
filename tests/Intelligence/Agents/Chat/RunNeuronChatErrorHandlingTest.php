<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Aws\BedrockRuntime\Exception\BedrockRuntimeException;
use Aws\Command;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\RunNeuronChatAction;
use Kanvas\Intelligence\Agents\Exceptions\ProviderContentBlockedException;
use Kanvas\Intelligence\Agents\Exceptions\UnknownToolRunsExceededException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\ReceptionistAgent;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Mockery;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Exceptions\RunInFlightException;
use NeuronAI\Exceptions\ToolRunsExceededException;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Workflow\WorkflowStatus;
use Override;
use PDOException;
use RuntimeException;
use Tests\Stubs\Intelligence\BusyThenAnsweringNeuronHandlerStub;
use Tests\Stubs\Intelligence\CapturingNeuronAgentStub;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\Stubs\Intelligence\ThrowingNeuronHandlerStub;
use Tests\TestCase;
use Throwable;

/**
 * A tool/provider failure must never leak internal detail (exception class, raw message, SQL,
 * DB host) into the channel-facing reply — only a humanized fallback, with the real detail going
 * to Sentry/KanvasConversationStore's usage field instead. See PR discussion: a duplicate-bill
 * insert once surfaced a raw `Illuminate\Database\UniqueConstraintViolationException` with the
 * production RDS hostname directly in a Slack message.
 */
class RunNeuronChatErrorHandlingTest extends TestCase
{
    use DatabaseTransactions;

    public function testDuplicateEntryErrorGetsAHumanizedExplanationInsteadOfRawSql(): void
    {
        $response = $this->runChatWithThrowingHandler($this->uniqueConstraintViolation());

        $this->assertStringContainsString('It looks like that already exists', $response);
        $this->assertStringNotContainsString('UniqueConstraintViolationException', $response);
        $this->assertStringNotContainsString('rds.amazonaws.com', $response);
        $this->assertStringNotContainsString('bills_vendor_number_uq', $response);
    }

    public function testGenericErrorGetsAHumanizedFallbackNotTheRawException(): void
    {
        $response = $this->runChatWithThrowingHandler(new RuntimeException('Gemini returned STOP with no parts'));

        $this->assertStringContainsString('I ran into a hiccup processing that', $response);
        $this->assertStringNotContainsString('RuntimeException', $response);
        $this->assertStringNotContainsString('Gemini returned STOP', $response);
    }

    /**
     * The prose only helps when a human reads it. A caller that files the reply for a pipeline —
     * the newsroom publishes what the agent writes — would otherwise publish "I ran into a hiccup
     * processing that" as an article (KANVAS-ECOSYSTEM-691, Gemini answering with no `parts`).
     */
    public function testAFailureIsRaisedInsteadOfHumanizedWhenTheCallerOptsOut(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Gemini returned STOP with no parts');

        $this->runChatWithThrowingHandler(
            new RuntimeException('Gemini returned STOP with no parts'),
            fallbackOnFailure: false
        );
    }

    /**
     * KANVAS-ECOSYSTEM-6JE: a refused email turn logged "I ran into a hiccup" as a completed reply to an
     * email nobody answered. A failed turn is a failed row, and carries the fallback only when it was sent.
     */
    public function testAFailedTurnIsLoggedAsFailedAndCarriesTheFallbackOnlyWhenItWasSent(): void
    {
        $this->runChatWithThrowingHandler(new RuntimeException('provider down'));
        $delivered = $this->latestAssistantRow();

        $this->assertSame('failed', $delivered->status);
        $this->assertStringContainsString('I ran into a hiccup', (string) $delivered->content);
        $this->assertSame('provider down', json_decode((string) $delivered->meta, true)['message']);

        try {
            $this->runChatWithThrowingHandler(new RuntimeException('provider down'), fallbackOnFailure: false);
        } catch (RuntimeException) {
        }
        $undelivered = $this->latestAssistantRow();

        $this->assertSame('failed', $undelivered->status);
        $this->assertSame('', (string) $undelivered->content, 'Nothing was sent, so nothing is quoted');
        $this->assertSame(RuntimeException::class, json_decode((string) $undelivered->meta, true)['error']);
    }

    private function latestAssistantRow(): object
    {
        return DB::connection('intelligence')->table('agent_conversation_messages')
            ->where('agent', ThrowingNeuronHandlerStub::class)
            ->where('role', 'assistant')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    public function testAHumanizedFailureIsLoggedWithItsRealCause(): void
    {
        Log::spy();

        $this->runChatWithThrowingHandler(new RuntimeException('Gemini returned STOP with no parts'));

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => $message === 'Neuron chat turn failed'
                && $context['exception'] === RuntimeException::class
                && $context['error'] === 'Gemini returned STOP with no parts'
                && $context['handler'] === ThrowingNeuronHandlerStub::class
                && str_contains($context['fallback'], 'I ran into a hiccup'))
            ->once();
    }

    public function testARethrownFailureIsStillLogged(): void
    {
        Log::spy();

        try {
            $this->runChatWithThrowingHandler(
                new RuntimeException('Gemini returned STOP with no parts'),
                fallbackOnFailure: false
            );
            $this->fail('Expected the failure to be rethrown.');
        } catch (RuntimeException) {
        }

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context) => $message === 'Neuron chat turn failed'
                && $context['fallback_on_failure'] === false)
            ->once();
    }

    /**
     * A prospect is talking to a persona, so no failure may read as a broken system — not the hiccup,
     * not an overloaded AI, not a safety filter. Internal agents keep the explanatory copy above.
     */
    public function testACustomerFacingAgentOnlyAsksWhatThePersonMeant(): void
    {
        $failures = [
            new RuntimeException('Gemini returned STOP with no parts'),
            $this->providerOverload(503),
            $this->contentBlocked(),
            $this->uniqueConstraintViolation(),
        ];

        foreach ([SalesAgent::class, ReceptionistAgent::class] as $agentTypeHandler) {
            foreach ($failures as $failure) {
                $this->assertSame(
                    'What do you mean?',
                    $this->runChatWithThrowingHandler($failure, agentTypeHandler: $agentTypeHandler),
                    sprintf('%s answering a %s', class_basename($agentTypeHandler), $failure::class),
                );
            }
        }
    }

    public function testAnInternalAgentNeverGetsTheCustomerFacingFallback(): void
    {
        $response = $this->runChatWithThrowingHandler(new RuntimeException('Gemini returned STOP with no parts'));

        $this->assertNotSame('What do you mean?', $response);
    }

    private function runChatWithThrowingHandler(
        Throwable $exception,
        bool $fallbackOnFailure = true,
        string $agentTypeHandler = ThrowingNeuronHandlerStub::class
    ): string {
        return new RunNeuronChatAction(
            agent: $this->agentFor($agentTypeHandler),
            session: null,
            message: 'process this invoice',
            app: app(Apps::class),
            user: auth()->user(),
            handler: new ThrowingNeuronHandlerStub($exception),
            fallbackOnFailure: $fallbackOnFailure,
        )->execute();
    }

    private function agentFor(string $agentTypeHandler): Agent
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $agentType = AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => $agentTypeHandler]);

        return Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['agent_type_id' => $agentType->getId()]);
    }

    /**
     * KANVAS-ECOSYSTEM-6JE: a second email on a thread whose run still held its lease was refused and
     * the webhook failed. The turn waits for the thread instead.
     */
    public function testABusyThreadIsWaitedForNotFailed(): void
    {
        $handler = new BusyThenAnsweringNeuronHandlerStub(busyCalls: 2, reply: 'answered after the lease');
        $action = $this->actionWithHandler($handler);

        $this->assertSame('answered after the lease', $action->execute());
        $this->assertSame(3, $handler->calls);
        $this->assertSame([5, 5], $action->pauses, 'One poll per refusal, none after the answer');
    }

    public function testAThreadStillBusyPastTheWaitFailsAsBefore(): void
    {
        $handler = new BusyThenAnsweringNeuronHandlerStub(busyCalls: 1_000);
        $action = $this->actionWithHandler($handler, fallbackOnFailure: false);

        try {
            $action->execute();
            $this->fail('A thread busy past the wait must surface the refusal');
        } catch (RunInFlightException) {
            $this->assertSame(31, $handler->calls, 'One try, then one per 5 s poll across the 150 s wait');
        }
    }

    /**
     * A worker restarted mid-turn leaves its run's lease where the last step left it. Once it expires
     * the next start supersedes the dead run, so a turn that sees the end coming waits for it.
     */
    public function testADeadRunsLeaseIsWaitedOutInsteadOfFailingTheTurn(): void
    {
        $handler = new BusyThenAnsweringNeuronHandlerStub(busyCalls: 40, reply: 'recovered', leaseExpiresAt: time() + 200);
        $action = $this->actionWithHandler($handler);

        $this->assertSame('recovered', $action->execute());
        $this->assertSame(41, $handler->calls, 'Waited 200 s, past the 150 s a live run gets');
        $this->assertSame(200_000, $action->threadWaitMs());
    }

    /**
     * The same message redelivered finds its own dead run and asks the engine to continue it by id; the
     * engine refuses that too while the lease is fresh, so recovery has to wait inside the same loop or
     * the person gets the hiccup a minute before the lease would have cleared.
     */
    public function testRecoveryOfADeadRunWaitsForItsLeaseInsteadOfFailing(): void
    {
        $handler = new class () extends CapturingNeuronAgentStub {
            public int $recoveries = 0;

            #[Override]
            public function recoverInterruptedRun(Message $inbound): ?AgentState
            {
                if (++$this->recoveries <= 40) {
                    throw new RunInFlightException(
                        workflowId: 'thread-1',
                        runId: 'run-1',
                        status: WorkflowStatus::Running,
                        executionAttempt: 1,
                        leaseExpiresAt: time() + 200,
                        reservedRunId: 'run-1',
                    );
                }

                return new AgentState()->setResponse(new ProviderResponse(message: new AssistantMessage('recovered')));
            }

            #[Override]
            public function chat(Message|array $messages = [], bool $stream = false): AgentState
            {
                throw new RuntimeException('A recoverable run must be continued, never restarted');
            }
        };
        $handler->setConfiguration(agent: $this->agentFor(ThrowingNeuronHandlerStub::class), user: auth()->user());
        $action = $this->actionWithHandler($handler);

        $this->assertSame('recovered', $action->execute());
        $this->assertSame(41, $handler->recoveries);
        $this->assertSame(200_000, $action->threadWaitMs());
    }

    /**
     * Gemini reports thought tokens, the per-step usage row carries them as reasoning_tokens, and the
     * turn total is summed from whatever keys the rows have. A key the accumulator was not seeded with
     * must not fail the turn.
     */
    public function testAStepThatReportsReasoningTokensDoesNotFailTheTurn(): void
    {
        $handler = new class () extends CapturingNeuronAgentStub {
        };
        $handler->capturedProvider = new class () extends FakeNeuronProvider {
            #[Override]
            public function chat(Message ...$messages): ProviderResponse
            {
                return $this->respond(
                    new AssistantMessage('thought about it')->setUsage(new Usage(inputTokens: 10, outputTokens: 5, reasoningTokens: 7)),
                );
            }
        };
        $handler->setConfiguration(agent: $this->agentFor(ThrowingNeuronHandlerStub::class), user: auth()->user());

        $this->assertSame('thought about it', $this->actionWithHandler($handler)->execute());
    }

    public function testEvenADeadLeaseIsNotWaitedForForever(): void
    {
        $handler = new BusyThenAnsweringNeuronHandlerStub(busyCalls: 1_000, leaseExpiresAt: time() + 200);
        $action = $this->actionWithHandler($handler, fallbackOnFailure: false);

        try {
            $action->execute();
            $this->fail('A lease that never clears must surface the refusal');
        } catch (RunInFlightException) {
            $this->assertSame(91, $handler->calls, 'One try, then one per 5 s poll across 150 s plus the 300 s recovery window');
        }
    }

    /**
     * The pause is recorded, not slept.
     */
    private function actionWithHandler(object $handler, bool $fallbackOnFailure = true): RunNeuronChatAction
    {
        return new class (
            agent: $this->agentFor(ThrowingNeuronHandlerStub::class),
            session: null,
            message: 'second email on the same thread',
            app: app(Apps::class),
            user: auth()->user(),
            handler: $handler,
            fallbackOnFailure: $fallbackOnFailure,
        ) extends RunNeuronChatAction {
            /** @var list<int> */
            public array $pauses = [];

            #[Override]
            protected function pause(int $seconds): void
            {
                $this->pauses[] = $seconds;
            }
        };
    }

    /**
     * A 503 from the model provider is not a fault in the request, so the generic copy sends the
     * person to rephrase something that was never wrong — and offers a hand-off to a human for what
     * a retry fixes by itself.
     */
    public function testAnOverloadedModelProviderTellsThePersonToTryAgain(): void
    {
        $response = $this->runChatWithThrowingHandler($this->providerOverload(503));

        $this->assertStringContainsString('overloaded', $response);
        $this->assertStringContainsString('again', $response);
        $this->assertStringNotContainsString('I ran into a hiccup', $response);
        $this->assertStringNotContainsString('rephrasing', $response);
    }

    /** Narrowing a name or a date range, the spent-budget advice, cannot supply a tool the agent lacks. */
    public function testALoopOnAMissingToolIsNotAnsweredWithTheNarrowYourLookupAdvice(): void
    {
        $response = $this->runChatWithThrowingHandler(
            new UnknownToolRunsExceededException('Tool nutrition_totals is not one this agent has')
        );

        $this->assertStringContainsString('a tool I do not have', $response);
        $this->assertStringNotContainsString('narrow it down', $response);
        $this->assertStringNotContainsString('nutrition_totals', $response);
    }

    /**
     * Found in testing: a desktop task that ran out of screenshots was told "I kept retrying the same lookup",
     * which read as nonsense. The reply names the tool and says the work can carry on.
     */
    public function testASpentToolBudgetNamesTheToolInsteadOfBlamingALookup(): void
    {
        $response = $this->runChatWithThrowingHandler(
            new ToolRunsExceededException('Tool computer_screenshot has been executed too many times - 10')
        );

        $this->assertStringContainsString('I used computer_screenshot as many times as one turn allows', $response);
        $this->assertStringContainsString('Ask me to carry on', $response);
        $this->assertStringNotContainsString('same lookup', $response);
    }

    /** Same fault, whichever provider reports it — 408 Bedrock timeout, 429 rate limit, 529 Anthropic overloaded, 5xx. */
    public function testEveryTransientProviderStatusReadsAsRetryable(): void
    {
        foreach ([408, 429, 500, 502, 503, 504, 529] as $status) {
            $response = $this->runChatWithThrowingHandler($this->providerOverload($status));

            $this->assertStringContainsString(
                'overloaded',
                $response,
                sprintf('HTTP %d should read as a transient provider fault.', $status),
            );
        }
    }

    /** A 4xx is a bad request of ours; telling someone to retry it would loop them. */
    public function testAClientErrorIsNotTreatedAsRetryable(): void
    {
        $response = $this->runChatWithThrowingHandler($this->providerOverload(400));

        $this->assertStringContainsString('I ran into a hiccup', $response);
        $this->assertStringNotContainsString('overloaded', $response);
    }

    /**
     * KANVAS-ECOSYSTEM-707: an agent set to a model its AWS account had not been cleared for answered
     * 200 turns with "try rephrasing". Nothing the person writes changes it; an admin has to.
     */
    public function testAModelTheAccountCannotUseIsExplainedAsASetupProblemAndStillReported(): void
    {
        $handler = Mockery::spy(ExceptionHandler::class);
        $this->app->instance(ExceptionHandler::class, $handler);

        $response = $this->runChatWithThrowingHandler($this->modelNotEnabledOnBedrock());

        $this->assertStringContainsString('is not available', $response);
        $this->assertStringContainsString('admin', $response);
        $this->assertStringNotContainsString('rephrasing', $response);
        $this->assertStringNotContainsString('overloaded', $response);
        $this->assertStringNotContainsString('use case', strtolower($response));
        $this->assertStringNotContainsString('anthropic', strtolower($response));
        $handler->shouldHaveReceived('report')->once();
    }

    /** A 404 that is not Bedrock's can be a tool's own request; the model's setup is not to blame for it. */
    public function testANotFoundFromAnythingButBedrockIsNotBlamedOnTheModelSetup(): void
    {
        $response = $this->runChatWithThrowingHandler($this->notFoundOutsideBedrock());

        $this->assertStringContainsString('I ran into a hiccup', $response);
        $this->assertStringNotContainsString('is not available', $response);
    }

    /** The detail still has to stay out of the channel — same rule as every other fallback here. */
    public function testTheProviderResponseBodyNeverReachesTheReply(): void
    {
        $response = $this->runChatWithThrowingHandler($this->providerOverload(503));

        $this->assertStringNotContainsString('generativelanguage.googleapis.com', $response);
        $this->assertStringNotContainsString('ServerException', $response);
        $this->assertStringNotContainsString('gemini', strtolower($response));
    }

    /** KANVAS-ECOSYSTEM-6EQ: a safety block was answered with the generic hiccup and sent to Sentry. */
    public function testASafetyBlockTellsThePersonWhyInsteadOfTheHiccup(): void
    {
        $response = $this->runChatWithThrowingHandler($this->contentBlocked());

        $this->assertStringContainsString('safety filter blocked', $response);
        $this->assertStringNotContainsString('I ran into a hiccup', $response);
        $this->assertStringNotContainsString('PROHIBITED_CONTENT', $response);
        $this->assertStringNotContainsString('gemini', strtolower($response));
    }

    public function testASafetyBlockIsNotReportedAsAnError(): void
    {
        $handler = Mockery::spy(ExceptionHandler::class);
        $this->app->instance(ExceptionHandler::class, $handler);

        $this->runChatWithThrowingHandler($this->contentBlocked());

        $handler->shouldNotHaveReceived('report');
    }

    private function contentBlocked(): ProviderContentBlockedException
    {
        return new ProviderContentBlockedException(
            blockReason: 'PROHIBITED_CONTENT',
            message: 'Gemini blocked the request (PROHIBITED_CONTENT), model gemini-3.8-flash, prompt tokens 81316.',
        );
    }

    private function modelNotEnabledOnBedrock(): BedrockRuntimeException
    {
        $url = 'https://bedrock-runtime.us-east-1.amazonaws.com/model/global.anthropic.claude-sonnet-4-6/converse';
        $body = '{"message":"Model use case details have not been submitted for this account. '
            . 'Fill out the Anthropic use case details form before using the model."}';

        $refused = new ClientException(
            'Client error: `POST ' . $url . '` resulted in a `404 Not Found` response',
            new Request('POST', $url),
            new Response(404, [], $body),
        );

        return new BedrockRuntimeException(
            'Error executing "Converse" on "' . $url . '"; AWS HTTP error: ResourceNotFoundException (client): ' . $body,
            new Command('Converse'),
            [
                'response' => new Response(404, [], $body),
                'code' => 'ResourceNotFoundException',
            ],
            $refused,
        );
    }

    private function notFoundOutsideBedrock(): ClientException
    {
        $url = 'https://api.example-crm.test/v2/contacts/991';

        return new ClientException(
            sprintf('Client error: `GET %s` resulted in a `404 Not Found` response', $url),
            new Request('GET', $url),
            new Response(404, [], '{"error":"contact not found"}'),
        );
    }

    private function providerOverload(int $status): ServerException
    {
        return new ServerException(
            sprintf(
                'Server error: `POST https://generativelanguage.googleapis.com/v1beta/models/'
                . 'gemini-3.7-flash:generateContent` resulted in a `%d` response',
                $status,
            ),
            new Request('POST', 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.7-flash:generateContent'),
            new Response($status, [], '{"error":{"code":' . $status . ',"message":"This model is currently experiencing high demand."}}'),
        );
    }

    private function uniqueConstraintViolation(): UniqueConstraintViolationException
    {
        return new UniqueConstraintViolationException(
            'accounting',
            "insert into bills (bill_number, apps_id, companies_id) values ('1498', 31, 9659)",
            [],
            new PDOException(
                'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '
                . "'31-9659-148291-1498-MDF' for key 'bills.bills_vendor_number_uq' "
                . '(Connection: accounting, Host: prod-kanvas-niche-cluster-cvyag02o4s55.us-east-1.rds.amazonaws.com, Port: 3306)'
            ),
        );
    }
}
