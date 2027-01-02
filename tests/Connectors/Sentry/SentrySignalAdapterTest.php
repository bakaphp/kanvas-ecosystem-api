<?php

declare(strict_types=1);

namespace Tests\Connectors\Sentry;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Sentry\Enums\ConfigurationEnum;
use Kanvas\Connectors\Sentry\SentrySignalAdapter;
use Kanvas\NervousSystem\Orchestrator\Routing\Models\SignalReview;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\NervousSystem\Project\Jobs\WakeAgentForProjectJob;
use Kanvas\NervousSystem\Project\Models\ProjectIngest;
use Laravel\Ai\StructuredAnonymousAgent;
use Mockery;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

class SentrySignalAdapterTest extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'workflow', 'intelligence', 'social'];

    private const string SECRET = 'test-client-secret-for-signing';

    private function connectedCompany(): Companies
    {
        $company = $this->freshCompany();
        $company->setEncrypted(ConfigurationEnum::CLIENT_SECRET->value, self::SECRET);

        return $company;
    }

    /**
     * Shaped like the `issue.created` example in Sentry's integration-platform webhook docs; the
     * project, title and numbers are made up.
     *
     * @param array<string, mixed> $issue
     *
     * @return array<string, mixed>
     */
    private function delivery(string $action = 'created', array $issue = []): array
    {
        return [
            'action' => $action,
            'installation' => ['uuid' => '0b6a8b2e-1111-4c4c-9a9a-000000000001'],
            'data' => [
                'issue' => $issue + [
                    'id' => (string) random_int(100000000, 999999999),
                    'shortId' => 'STOREFRONT-1A',
                    'title' => "TypeError: Cannot read properties of undefined (reading 'tax')",
                    'culprit' => 'app/Checkout/TaxCalculator.php in calculate',
                    'level' => 'error',
                    'status' => 'unresolved',
                    'substatus' => 'new',
                    'platform' => 'php',
                    'project' => ['id' => '42', 'name' => 'storefront', 'slug' => 'storefront', 'platform' => 'php'],
                    'metadata' => [
                        'type' => 'TypeError',
                        'value' => "Cannot read properties of undefined (reading 'tax')",
                    ],
                    'permalink' => 'https://example-org.sentry.io/issues/1234/',
                    'web_url' => 'https://example-org.sentry.io/issues/1234/',
                    'count' => '3',
                    'userCount' => 2,
                    'firstSeen' => '2026-12-21T10:00:00.000000Z',
                    'lastSeen' => '2026-12-21T10:05:00.000000Z',
                ],
            ],
            'actor' => ['type' => 'application', 'id' => 'sentry', 'name' => 'Sentry'],
        ];
    }

    private function request(string $body, ?string $signature): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_SENTRY_HOOK_RESOURCE' => 'issue'];

        if ($signature !== null) {
            $server['HTTP_SENTRY_HOOK_SIGNATURE'] = $signature;
        }

        return Request::create(
            uri: 'https://localhost/v1/receiver/x',
            method: 'POST',
            server: $server,
            content: $body,
        );
    }

    private function sign(string $body, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    public function testAValidSignaturePasses(): void
    {
        $body = (string) json_encode($this->delivery());

        $adapter = new SentrySignalAdapter();

        $request = $this->request($body, $this->sign($body));

        $this->assertTrue($adapter->authenticate($request, $this->connectedCompany()));
    }

    public function testAForgedTamperedUnsignedOrUnconnectedRequestIsRefused(): void
    {
        $company = $this->connectedCompany();
        $body = (string) json_encode($this->delivery());
        $adapter = new SentrySignalAdapter();

        $this->assertFalse($adapter->authenticate($this->request($body . ' ', $this->sign($body)), $company));
        $wrongSecret = $this->sign($body, 'another-secret');

        $this->assertFalse($adapter->authenticate($this->request($body, $wrongSecret), $company));
        $this->assertFalse($adapter->authenticate($this->request($body, null), $company));
        $this->assertFalse($adapter->authenticate($this->request($body, $this->sign($body)), $this->freshCompany()));
        $this->assertFalse($adapter->isSigned($this->freshCompany()));
        $this->assertTrue($adapter->isSigned($company));
    }

    public function testTheReceiverAcceptsOnlyDeliveriesSignedWithTheCompanySecret(): void
    {
        Queue::fake();

        $receiver = $this->orchestratorReceiver(
            app(Apps::class),
            $this->connectedCompany(),
            $this->testUser(),
            ['signal_source' => 'read_ai']
        );
        $uri = '/v1/receiver/' . $receiver->uuid;
        $body = (string) json_encode($this->delivery());
        $headers = static fn (string $signature): array => [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SENTRY_HOOK_RESOURCE' => 'issue',
            'HTTP_SENTRY_HOOK_SIGNATURE' => $signature,
        ];

        $post = fn (array $server, string $query = '') => $this->call(
            method: 'POST',
            uri: $uri . $query,
            server: $server,
            content: $body,
        );
        $valid = $headers($this->sign($body));
        $post($valid)->assertSuccessful();
        $post($headers($this->sign($body, 'forged')))->assertStatus(401);
        $post($valid, '?transcript=unsigned')->assertStatus(401);
        unset($valid['HTTP_SENTRY_HOOK_SIGNATURE']);
        $post($valid)->assertStatus(401);

        Queue::assertPushed(ProcessOrchestratorSignalJob::class, 1);
    }

    public function testAmbiguousSignaturesAndNonJsonAreRefused(): void
    {
        $company = $this->connectedCompany();
        $adapter = new SentrySignalAdapter();
        $request = $this->request('{}', $this->sign('{}'));
        $request->headers->set(SentrySignalAdapter::SIGNATURE_HEADER, [$this->sign('{}'), 'other']);
        $this->assertFalse($adapter->authenticate($request, $company));
        $request->headers->set(SentrySignalAdapter::SIGNATURE_HEADER, $this->sign('{}'));
        $request->headers->set('Content-Type', 'text/plain');
        $this->assertFalse($adapter->authenticate($request, $company));
    }

    public function testOnlySentryClaimsARequestByItsHeaders(): void
    {
        $body = (string) json_encode($this->delivery());
        $headers = $this->request($body, $this->sign($body))->headers;

        foreach (SignalSourceEnum::cases() as $source) {
            $expected = $source === SignalSourceEnum::SENTRY;

            $this->assertSame($expected, $source->adapter()->claims($headers), $source->value);
        }
    }

    public function testANewIssueBecomesAnErrorReportForACodingAgent(): void
    {
        $delivery = $this->delivery();
        $issueId = $delivery['data']['issue']['id'];

        $signal = new SentrySignalAdapter()->parse($delivery, $this->connectedCompany());

        $this->assertSame(SignalSourceEnum::SENTRY, $signal->source);
        $this->assertSame(ProjectIngestTypeEnum::ERROR_REPORT, $signal->kind);
        $this->assertSame($issueId, $signal->externalId);
        $this->assertStringStartsWith('STOREFRONT-1A: TypeError', $signal->title);
        $this->assertStringContainsString('New issue in Sentry (STOREFRONT-1A)', $signal->content);
        $this->assertStringContainsString('Project: storefront', $signal->content);
        $this->assertStringContainsString('Culprit: app/Checkout/TaxCalculator.php in calculate', $signal->content);
        $this->assertStringContainsString('Events: 3', $signal->content);
        $this->assertStringContainsString('Users affected: 2', $signal->content);
        $this->assertStringContainsString('First seen: 2026-12-21T10:00:00.000000Z', $signal->content);
        $this->assertStringContainsString('Link: https://example-org.sentry.io/issues/1234/', $signal->content);
        $this->assertStringNotContainsString(self::SECRET, $signal->content);
        $this->assertSame('https://example-org.sentry.io/issues/1234/', $signal->metadata['report_url']);
    }

    public function testARepeatedDeliveryIsSignalledOnce(): void
    {
        $company = $this->connectedCompany();
        $delivery = $this->delivery();
        $adapter = new SentrySignalAdapter();

        $this->assertNotSame('', $adapter->parse($delivery, $company)->content);
        $this->assertSame('', $adapter->parse($delivery, $company)->content);
    }

    public function testARegressionIsSignalledEvenAfterTheIssueWasCreated(): void
    {
        $company = $this->connectedCompany();
        $created = $this->delivery();
        $regressed = $this->delivery(
            'unresolved',
            ['id' => $created['data']['issue']['id'], 'substatus' => 'regressed']
        );
        $adapter = new SentrySignalAdapter();

        $this->assertNotSame('', $adapter->parse($created, $company)->content);
        $signal = $adapter->parse($regressed, $company);

        $this->assertStringContainsString('Regression in Sentry', $signal->content);
        $this->assertSame('2026-12-21T10:05:00.000000Z', $signal->occurredAt);
        $this->assertSame('', $adapter->parse($regressed, $company)->content);
        $regressed['data']['issue']['lastSeen'] = '2026-12-21T11:00:00Z';
        $this->assertNotSame('', $adapter->parse($regressed, $company)->content);
        $created['data']['issue']['lastSeen'] = '2026-12-21T11:00:00Z';
        $this->assertSame('', $adapter->parse($created, $company)->content);
    }

    public function testMalformedOrSkippedIssuesCannotBecomeTranscripts(): void
    {
        $company = $this->connectedCompany();
        $invalid = $this->delivery();
        $invalid['action'] = ['created'];
        foreach ([
            $invalid,
            $this->delivery(issue: ['id' => true]),
            $this->delivery(issue: ['id' => "123\nprivate"]),
            $this->delivery('unresolved', ['substatus' => []]),
            $this->delivery('resolved'),
        ] as $payload) {
            $payload['transcript'] = 'unrelated text';
            $this->assertNull(SignalSourceEnum::parseWithFallback($payload, SignalSourceEnum::SENTRY, $company));
        }

        $delivery = $this->delivery(issue: ['level' => []]);
        $this->assertNotSame('', new SentrySignalAdapter()->parse($delivery, $company)->content);
    }

    public function testDuplicateLogsContainOnlySafeIdentifiersAndReason(): void
    {
        $company = $this->connectedCompany();
        $delivery = $this->delivery(issue: ['title' => self::SECRET]);
        $adapter = new SentrySignalAdapter();
        $adapter->parse($delivery, $company);
        Log::spy();
        $adapter->parse($delivery, $company);
        Log::shouldHaveReceived('info')->once()->with('Sentry issue not signalled', [
            'company_id' => $company->getId(),
            'issue_id' => $delivery['data']['issue']['id'],
            'action' => 'created',
            'reason' => 'already signalled',
        ]);
    }

    public function testResolvedAssignedArchivedAndHandReopenedIssuesAreNotWork(): void
    {
        $company = $this->connectedCompany();
        $adapter = new SentrySignalAdapter();

        foreach (['resolved', 'assigned', 'archived', 'ignored'] as $action) {
            $this->assertSame('', $adapter->parse($this->delivery($action), $company)->content, $action);
        }

        $reopened = $this->delivery('unresolved', ['substatus' => 'ongoing']);
        $this->assertSame('', $adapter->parse($reopened, $company)->content);
    }

    public function testAnIssueBelowTheMinimumLevelIsNotSignalled(): void
    {
        $company = $this->connectedCompany();
        $adapter = new SentrySignalAdapter();

        $this->assertSame('', $adapter->parse($this->delivery(issue: ['level' => 'warning']), $company)->content);

        $company->set(ConfigurationEnum::MIN_LEVEL->value, 'warning');
        $this->assertNotSame('', $adapter->parse($this->delivery(issue: ['level' => 'warning']), $company)->content);
        $this->assertSame('', $adapter->parse($this->delivery(issue: ['level' => 'info']), $company)->content);

        $company->set(ConfigurationEnum::MIN_LEVEL->value, ['invalid']);
        $this->assertSame('', $adapter->parse($this->delivery(issue: ['level' => 'warning']), $company)->content);
        $this->assertNotSame('', $adapter->parse($this->delivery(), $company)->content);
    }

    public function testIssuesOverTheDailyCapAreNotSignalled(): void
    {
        $company = $this->connectedCompany();
        $company->set(ConfigurationEnum::DAILY_SIGNAL_CAP->value, 2);
        $adapter = new SentrySignalAdapter();

        $contents = array_map(
            fn (): string => $adapter->parse($this->delivery(), $company)->content,
            range(1, 3)
        );

        $this->assertNotSame('', $contents[0]);
        $this->assertNotSame('', $contents[1]);
        $this->assertSame('', $contents[2]);
    }

    public function testAPayloadWithMissingFieldsStillReadsOrIsIgnored(): void
    {
        $company = $this->connectedCompany();
        $adapter = new SentrySignalAdapter();

        $issueId = (string) random_int(100000000, 999999999);
        $bare = ['action' => 'created', 'data' => ['issue' => ['id' => $issueId]]];
        $signal = $adapter->parse($bare, $company);

        $this->assertSame('Untitled Sentry issue', $signal->title);
        $this->assertSame("New issue in Sentry: Untitled Sentry issue\nIssue ID: {$issueId}", $signal->content);
        $this->assertNull($signal->occurredAt);

        foreach ([[], ['action' => 'created'], ['action' => 'created', 'data' => ['issue' => 'x']]] as $payload) {
            $this->assertSame('', $adapter->parse($payload, $company)->content);
        }
    }

    public function testSkippedIssuesCanRetryWhenTheUtcBudgetReopens(): void
    {
        $company = $this->connectedCompany();
        $adapter = new SentrySignalAdapter();
        $delivery = $this->delivery();
        $this->travelTo(Carbon::parse('2026-12-21 23:59:59 UTC'));
        $company->set(ConfigurationEnum::DAILY_SIGNAL_CAP->value, 0);
        $this->assertSame('', $adapter->parse($delivery, $company)->content);
        $company->set(ConfigurationEnum::DAILY_SIGNAL_CAP->value, 1);
        $this->assertNotSame('', $adapter->parse($delivery, $company)->content);
        $next = $this->delivery();
        $this->assertSame('', $adapter->parse($next, $company)->content);
        $this->travel(1)->seconds();
        $this->assertNotSame('', $adapter->parse($next, $company)->content);
        $this->assertSame('', $adapter->parse($delivery, $company)->content);
    }

    public function testFailedCounterDoesNotClaimTheIssue(): void
    {
        $company = $this->connectedCompany();
        $adapter = new SentrySignalAdapter();
        $delivery = $this->delivery();
        $cache = Cache::getFacadeRoot();
        $mock = Mockery::mock($cache);
        $mock->shouldReceive('increment')->once()->andReturn(false);
        Cache::swap($mock);

        try {
            $this->assertSame('', $adapter->parse($delivery, $company)->content);
        } finally {
            Cache::swap($cache);
        }
        $this->assertNotSame('', $adapter->parse($delivery, $company)->content);
    }

    /**
     * A company's settings are only read for a request Sentry's own signature authenticated.
     */
    public function testWithoutTheCompanyNothingIsSignalled(): void
    {
        $this->assertSame('', new SentrySignalAdapter()->parse($this->delivery())->content);
        $this->assertNull(SignalSourceEnum::parseWithFallback($this->delivery(), SignalSourceEnum::READ_AI));
    }

    public function testTheOrchestratorHoldsANewIssueOnceWithoutWakingTheProject(): void
    {
        Bus::fake([WakeAgentForProjectJob::class]);
        $this->fakeFileStorage();

        $app = app(Apps::class);
        $company = $this->connectedCompany();
        $user = $this->testUser();
        $storefront = $this->makeProject($app, $company, $user, 'Storefront ' . Str::random(6));
        $this->makeProject($app, $company, $user, 'Marketing site ' . Str::random(6));
        $inbox = $this->makeProject(
            $app,
            $company,
            $user,
            'Inbox',
        );
        $receiver = $this->orchestratorReceiver(
            $app,
            $company,
            $user,
            [
                'signal_source' => 'sentry',
                'inbox_project_id' => $inbox->id,
                'orchestrator_agent_id' => $inbox->agent_id,
            ],
        );

        // One classification and no segmentation: an error report is never split into topics.
        StructuredAnonymousAgent::fake([
            ['candidate' => 'project:' . $storefront->getId(), 'confidence' => 0.9, 'reason' => 'Storefront checkout'],
        ]);

        $delivery = $this->delivery();
        $first = new ProcessOrchestratorSignalJob($this->callFor($receiver, $delivery))->execute();
        $second = new ProcessOrchestratorSignalJob($this->callFor($receiver, $delivery))->execute();

        $this->assertSame('approval', $first['status']);
        $review = SignalReview::findOrFail($first['review_id']);
        $this->assertSame($storefront->getId(), $review->items()->sole()->suggested_project_id);
        $this->assertSame('ignored', $second['status']);
        $this->assertSame(
            0,
            ProjectIngest::query()
                ->where('project_id', $storefront->getId())
                ->where('ingest_type', ProjectIngestTypeEnum::ERROR_REPORT->value)
                ->count()
        );
        Bus::assertNotDispatched(WakeAgentForProjectJob::class);
    }
}
