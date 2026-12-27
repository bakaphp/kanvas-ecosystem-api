<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\OpenCode\Client;
use Kanvas\Connectors\OpenCode\Enums\AgentCustomFieldEnum;
use Kanvas\Connectors\OpenCode\Enums\ConfigurationEnum;
use Kanvas\Connectors\OpenCode\OpenCodeHarness;
use Kanvas\Connectors\OpenCode\Services\CodingModelResolver;
use Kanvas\Connectors\OpenCode\Services\CodingRuntimeReadinessService;
use Kanvas\Connectors\OpenCode\Services\SessionConfigBuilder;
use Kanvas\Connectors\OpenCode\Support\CodingModelLimits;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\AbsorbHarnessTickAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\ContinueAfterModelLimitAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\DispatchHarnessTaskAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\HarnessTransport;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessUsage;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\HarnessStatusEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Exceptions\SessionEndedException;
use Kanvas\Intelligence\AgentRuntime\Harness\Jobs\PollHarnessSessionJob;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Transports\HttpHarnessTransport;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Channels\Models\Channel;
use PHPUnit\Framework\Attributes\Group;
use Tests\Intelligence\Integration\Harness\Concerns\FakesHarnessTransport;
use Tests\Intelligence\Integration\Harness\Concerns\MakesCodingJobs;
use Tests\Intelligence\Integration\Harness\Concerns\MocksCodingApp;
use Tests\TestCase;

/**
 * An agent that codes on the ChatGPT plan signed in on its machine: the plan first, the paid key only when the
 * plan runs out and only when it was set up. Serial because a dispatch reads app settings that live in Redis.
 */
#[Group('serial')]
final class CodingSubscriptionTest extends TestCase
{
    use DatabaseTransactions;
    use FakesHarnessTransport;
    use MakesCodingJobs;
    use MocksCodingApp;

    protected $connectionsToTransact = [null, 'ecosystem', 'intelligence', 'social'];

    private const array PLAN_ONLY = [
        AgentCustomFieldEnum::ACCOUNT->value => 'chatgpt',
        AgentCustomFieldEnum::MODEL->value => 'gpt-6.3-astra',
        AgentCustomFieldEnum::BACKUP_MODELS->value => 'gpt-6.2-sol, gpt-6-luna',
    ];

    private const array WITH_PAID_BACKUP = [
        ...self::PLAN_ONLY,
        AgentCustomFieldEnum::PAID_BACKUP_MODEL->value => 'gpt-6-luna',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Notification::fake();
    }

    public function testThePlanIsUsedThroughOpencodesOwnProviderWithNoKeyOnTheMachine(): void
    {
        $agent = $this->agent(self::PLAN_ONLY);
        $config = new SessionConfigBuilder($agent->app, agent: $agent)->toArray();

        // A declared provider block would replace the one that carries the login.
        $this->assertArrayNotHasKey('provider', $config);
        $this->assertSame('openai/gpt-6.3-astra', $config['model']);
        $this->assertSame(['*', 'openai'], array_column($config['experimental']['policies'], 'resource'));

        $resolver = new CodingModelResolver($agent->app, $agent);
        $this->assertSame('', $resolver->apiKey());
        $this->assertNotSame('OPENAI_API_KEY', $resolver->envVar());
    }

    public function testThePaidBackupIsASecondProviderWithItsOwnKeyName(): void
    {
        $agent = $this->agent(self::WITH_PAID_BACKUP);
        $config = new SessionConfigBuilder($agent->app, agent: $agent)->toArray();
        $resolver = new CodingModelResolver($agent->app, $agent);

        $this->assertSame('openai/gpt-6.3-astra', $config['model']);
        $this->assertSame([CodingModelResolver::PAID_BACKUP_PROVIDER], array_keys($config['provider']));
        $paid = $config['provider'][CodingModelResolver::PAID_BACKUP_PROVIDER];
        $this->assertSame([$resolver->envVar()], $paid['env']);
        $this->assertSame(['gpt-6-luna'], array_keys($paid['models']));
        $this->assertSame(
            ['*', 'openai', CodingModelResolver::PAID_BACKUP_PROVIDER],
            array_column($config['experimental']['policies'], 'resource')
        );
        $this->assertSame('sk-app-openai', $resolver->apiKey());
    }

    public function testModelsAreUsedInOrderAndReturnWhenThePlanResets(): void
    {
        $agent = $this->agent(self::WITH_PAID_BACKUP);
        $resolver = new CodingModelResolver($agent->app, $agent);
        $this->assertSame('openai/gpt-6.3-astra', $resolver->startingModel()?->reference());

        CodingModelLimits::remember($agent, 'gpt-6.3-astra', Carbon::now()->addHours(2));
        $this->assertSame('openai/gpt-6.2-sol', $resolver->startingModel()?->reference());

        CodingModelLimits::remember($agent, 'gpt-6.2-sol', Carbon::now()->addHours(5));
        CodingModelLimits::remember($agent, 'gpt-6-luna', Carbon::now()->addHours(5));
        $this->assertSame('api-backup/gpt-6-luna', $resolver->startingModel()?->reference());

        $this->travel(3)->hours();
        $this->assertSame('openai/gpt-6.3-astra', $resolver->startingModel()?->reference());
    }

    public function testAnUnknownAccountIsRefusedInsteadOfBillingTheKey(): void
    {
        $agent = $this->agent([...self::PLAN_ONLY, AgentCustomFieldEnum::ACCOUNT->value => 'chatgtp']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('chatgtp');

        new CodingModelResolver($agent->app, $agent)->provider();
    }

    public function testReadinessAsksForAKeyOnlyWhenThereIsAPaidBackup(): void
    {
        $noKey = [ConfigurationEnum::PROVIDER_API_KEY->value => ''];

        $this->assertSame([], $this->problems(self::PLAN_ONLY, $noKey));
        $this->assertCount(1, $this->problems(self::WITH_PAID_BACKUP, $noKey));
        $this->assertSame([], $this->problems(self::WITH_PAID_BACKUP));
    }

    public function testALimitedModelHandsTheSameSessionToTheNextOne(): void
    {
        [$session] = $this->subscriptionJob(self::WITH_PAID_BACKUP);
        $transport = $this->transport();

        $this->assertTrue($this->continueAfterLimit($session, $transport));

        $session->refresh();
        $this->assertSame(['openai', 'gpt-6.2-sol'], [$session->provider, $session->model]);
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->status);
        $this->assertSame(1, (int) $session->turn_offset);
        $this->assertSame('/api/session/ses_plan/model', $transport->requests[0][1]);
        $this->assertSame(['providerID' => 'openai', 'id' => 'gpt-6.2-sol'], $transport->requests[0][2]['model']);
        $this->assertSame('/api/session/ses_plan/prompt', $transport->requests[1][1]);
    }

    public function testThePaidModelTakesOverWhenThePlanRunsOutAndTheAskerIsTold(): void
    {
        [$session, $channel] = $this->subscriptionJob(self::WITH_PAID_BACKUP);
        $this->useUpTheBackups($session->agent);

        $this->assertTrue($this->continueAfterLimit($session, $this->transport()));

        $session->refresh();
        $this->assertSame(['api-backup', 'gpt-6-luna'], [$session->provider, $session->model]);
        $this->assertCount(1, $this->saidIn($channel, 'continues on the API key with gpt-6-luna'));
        $this->assertFalse(
            ContinueAfterModelLimitAction::appliesTo($session, $this->limitedTick()),
            'an API key out of credit has no reset to wait for'
        );
    }

    public function testWithoutAPaidBackupTheJobWaitsSaysItOnceAndGoesOnAfterTheReset(): void
    {
        [$session, $channel] = $this->subscriptionJob(self::PLAN_ONLY);
        $this->useUpTheBackups($session->agent);
        $transport = $this->transport();
        $tick = $this->limitedTick();

        $this->assertFalse($this->continueAfterLimit($session, $transport, $tick));
        $this->assertFalse($this->continueAfterLimit($session, $transport, $tick));

        $this->assertSame([], $transport->requests);
        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->refresh()->status);
        $this->assertCount(1, $this->saidIn($channel, 'waits and continues by itself'));

        $this->travel(3)->hours();
        $this->assertTrue($this->continueAfterLimit($session, $transport, $tick));
        $this->assertSame('gpt-6.3-astra', $session->refresh()->model);
        $this->assertCount(2, $transport->requests);
    }

    public function testAJobOnAnApiKeyIsNotTouched(): void
    {
        $session = $this->createSessionFor($this->agent([]), 'kanvas_managed');

        $this->assertFalse(ContinueAfterModelLimitAction::appliesTo($session, $this->limitedTick()));
    }

    public function testWorkOnThePlanCostsNothing(): void
    {
        [$session] = $this->subscriptionJob(self::PLAN_ONLY);
        $tick = new HarnessTick(
            status: HarnessStatusEnum::RUNNING,
            usage: new HarnessUsage(inputTokens: 5_000_000, outputTokens: 1_000_000),
            billedUsage: new HarnessUsage(),
        );

        new AbsorbHarnessTickAction($session, $tick, announce: false)->execute();

        $this->assertSame(0.0, (float) $session->refresh()->estimated_cost);
        $this->assertSame(5_000_000, (int) $session->input_tokens);
    }

    public function testAJobCanNameOneOfThePlansModelsAndNoOther(): void
    {
        $agent = $this->makeAgent();
        $this->configure($agent, self::WITH_PAID_BACKUP);
        $app = app(Apps::class);
        $endpoint = $app->get(ConfigurationEnum::STATIC_ENDPOINT->value);
        $app->set(ConfigurationEnum::STATIC_ENDPOINT->value, null);

        try {
            $task = new DispatchHarnessTaskAction(
                agent: $agent,
                task: 'Fix the login redirect',
                model: 'gpt-6.2-sol',
            )->execute();

            $session = AgentTaskSession::forAgentJob($agent, $task->getId());
            $this->assertSame(['openai', 'gpt-6.2-sol'], [$session?->provider, $session?->model]);
            $this->assertTrue($session?->usesSubscription());

            $this->expectException(ValidationException::class);
            $this->expectExceptionMessage('It can use: gpt-6.3-astra, gpt-6.2-sol, gpt-6-luna');
            new DispatchHarnessTaskAction(agent: $agent, task: 'Fix it', model: 'gpt-9')->execute();
        } finally {
            $app->set(ConfigurationEnum::STATIC_ENDPOINT->value, $endpoint);
        }
    }

    public function testTheJobGoesOnInsteadOfFailingWhenThePollFindsALimit(): void
    {
        [$session] = $this->subscriptionJob(self::WITH_PAID_BACKUP);

        $this->pollLimitedJob($session);

        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->refresh()->status);
        $this->assertSame('gpt-6.2-sol', $session->model);
        $this->assertNextPollIs(attempt: 8);
    }

    public function testWaitingForThePlanDoesNotUseTheJobsTimeLimit(): void
    {
        [$session] = $this->subscriptionJob(self::PLAN_ONLY);
        $this->useUpTheBackups($session->agent);

        $this->pollLimitedJob($session);

        $this->assertSame(HarnessStatusEnum::RUNNING->value, $session->refresh()->status);
        $this->assertNextPollIs(attempt: 7);
    }

    public function testAJobCancelledDuringTheSwitchStaysCancelled(): void
    {
        [$session] = $this->subscriptionJob(self::WITH_PAID_BACKUP);
        AgentTaskSession::query()->whereKey($session->getId())
            ->update(['status' => HarnessStatusEnum::CANCELLED->value]);
        $transport = $this->transport();

        try {
            $this->continueAfterLimit($session, $transport);
            $this->fail('The switch should have stopped.');
        } catch (SessionEndedException) {
            $this->assertSame('/api/session/ses_plan/interrupt', array_last($transport->requests)[1]);
            $this->assertSame(HarnessStatusEnum::CANCELLED->value, $session->refresh()->status);
        }
    }

    private function pollLimitedJob(AgentTaskSession $session): void
    {
        $session->endpoint = 'http://127.0.0.1:4096';
        $session->saveOrFail();
        $this->app->bind(HttpHarnessTransport::class, fn (): HarnessTransport => $this->transport([
            'message' => ['data' => [[
                'type' => 'idle',
                'time' => ['created' => Carbon::now()->getTimestampMs()],
                'outcome' => 'failed',
                'error' => ['type' => 'provider.quota', 'message' => 'The usage limit has been reached'],
            ]]],
        ]));

        new PollHarnessSessionJob(app(Apps::class), $session->getId(), attempt: 7)->handle();
    }

    private function assertNextPollIs(int $attempt): void
    {
        Bus::assertDispatchedTimes(PollHarnessSessionJob::class, 1);
        Bus::assertDispatched(
            PollHarnessSessionJob::class,
            static fn (PollHarnessSessionJob $job): bool => $job->attempt === $attempt
        );
    }

    /**
     * @param array<string, string> $settings
     * @return array{0: AgentTaskSession, 1: Channel}
     */
    private function subscriptionJob(array $settings): array
    {
        $agent = $this->makeAgent();
        $this->configure($agent, $settings);
        [$session, $channel] = $this->codingJobInAConversation(agent: $agent);

        $session->external_session_id = 'ses_plan';
        $session->credential_source = AgentTaskSession::SUBSCRIPTION;
        $session->provider = CodingModelResolver::SUBSCRIPTION_PROVIDER;
        $session->model = 'gpt-6.3-astra';
        $session->saveOrFail();

        return [$session, $channel];
    }

    private function createSessionFor(Agent $agent, string $credentialSource): AgentTaskSession
    {
        $session = new AgentTaskSession();
        $session->credential_source = $credentialSource;
        $session->provider = CodingModelResolver::SUBSCRIPTION_PROVIDER;
        $session->setRelation('agent', $agent);
        $session->setRelation('app', $agent->app);

        return $session;
    }

    /**
     * @param array<string, string> $settings
     */
    private function configure(Agent $agent, array $settings): void
    {
        foreach ($settings as $key => $value) {
            $agent->set($key, $value);
        }
    }

    private function useUpTheBackups(Agent $agent): void
    {
        foreach (['gpt-6.2-sol', 'gpt-6-luna'] as $model) {
            CodingModelLimits::remember($agent, $model, Carbon::now()->addHours(5));
        }
    }

    private function limitedTick(): HarnessTick
    {
        return new HarnessTick(
            status: HarnessStatusEnum::FAILED,
            usage: new HarnessUsage(),
            error: 'provider.quota (HTTP 429): The usage limit has been reached',
            closedTurns: 1,
            limitedUntil: Carbon::now()->addHours(2)->getTimestamp(),
        );
    }

    private function continueAfterLimit(
        AgentTaskSession $session,
        HarnessTransport $transport,
        ?HarnessTick $tick = null
    ): bool {
        $tick ??= $this->limitedTick();
        $this->assertTrue(ContinueAfterModelLimitAction::appliesTo($session, $tick));

        return new ContinueAfterModelLimitAction(
            $session,
            $tick,
            new OpenCodeHarness(new Client($transport)),
        )->execute();
    }

    /**
     * @param array<string, string> $agentSettings
     * @param array<string, string> $appOverrides
     * @return list<string>
     */
    private function problems(array $agentSettings, array $appOverrides = []): array
    {
        $agent = $this->agent(
            [AgentCustomFieldEnum::GIT_TOKEN->value => 'ghp-test', ...$agentSettings],
            $appOverrides
        );
        $service = new CodingRuntimeReadinessService();

        return $service->failures($service->checksForAgent($agent));
    }
}
