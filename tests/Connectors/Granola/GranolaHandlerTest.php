<?php

declare(strict_types=1);

namespace Tests\Connectors\Granola;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Granola\Enums\ConfigurationEnum;
use Kanvas\Connectors\Granola\Handlers\GranolaHandler;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Webhooks\ProcessOrchestratorSignalJob;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Models\Integrations;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

class GranolaHandlerTest extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'workflow', 'intelligence'];

    private const string ENDPOINTS_URL = 'public-api.granola.ai/v1/webhook-endpoints*';

    private function handler(Companies $company, string $apiKey = 'grn_first'): GranolaHandler
    {
        $row = Integrations::query()->where('name', 'granola')->where('apps_id', 0)->firstOrFail();

        return new GranolaHandler(
            app: app(Apps::class),
            company: $company,
            region: Regions::query()->where('apps_id', app(Apps::class)->getId())->first()
                ?? Regions::query()->firstOrFail(),
            data: ['api_key' => $apiKey],
            integration: $row,
        );
    }

    private function receiver(Companies $company): ReceiverWebhook
    {
        return $this->orchestratorReceiver(
            app(Apps::class),
            $company,
            $this->testUser(),
            ['signal_source' => 'read_ai']
        );
    }

    private static function secretFor(string $endpointId): string
    {
        return 'whsec_' . base64_encode('secret-' . $endpointId);
    }

    private function fakeGranola(string $endpointId = 'whe_aaaaaaaaaaaaaa', bool $personalKey = false): void
    {
        Http::fake([
            self::ENDPOINTS_URL => static fn (HttpRequest $request) => match (true) {
                $request->method() !== 'POST' => Http::response([], 204),
                $personalKey && $request['scopes'] === ['workspace'] => Http::response(
                    ['code' => 'VALIDATION_ERROR', 'message' => 'Invalid scopes'],
                    400
                ),
                default => Http::response(
                    [
                        'id' => $endpointId,
                        'object' => 'webhook_endpoint',
                        'signing_secret' => self::secretFor($endpointId),
                    ],
                    201
                ),
            },
        ]);
    }

    public function testSetupRegistersTheEndpointOnTheOrchestratorReceiverOnce(): void
    {
        $this->fakeGranola();
        $company = $this->freshCompany();
        $receiver = $this->receiver($company);

        $this->assertTrue($this->handler($company)->setup());
        $this->assertTrue($this->handler($company)->setup());

        Http::assertSentCount(1);
        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer grn_first')
            && $request['url'] === $receiver->getUrl()
            && $request['scopes'] === ['workspace']
            && $request['events'] === ['note.generated', 'note.access_granted']);

        $this->assertSame('whe_aaaaaaaaaaaaaa', $company->get(ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value));
        $secret = $company->get(ConfigurationEnum::SIGNING_SECRET->value);
        $this->assertSame(self::secretFor('whe_aaaaaaaaaaaaaa'), $secret);
        $this->assertTrue($company->isSecret(ConfigurationEnum::SIGNING_SECRET->value));
        $this->assertTrue($company->isSecret(ConfigurationEnum::API_KEY->value));
        $this->assertSame('workspace', $company->get(ConfigurationEnum::WEBHOOK_SCOPES->value));
    }

    public function testANewKeyRegistersAgainAndDeletesTheOldEndpoint(): void
    {
        $this->fakeGranola('whe_bbbbbbbbbbbbbb');
        $company = $this->freshCompany();
        $this->receiver($company);
        $company->setEncrypted(ConfigurationEnum::API_KEY->value, 'grn_first');
        $company->set(ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value, 'whe_aaaaaaaaaaaaaa');

        $this->handler($company, 'grn_second')->setup();

        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/webhook-endpoints/whe_aaaaaaaaaaaaaa')
            && $request->hasHeader('Authorization', 'Bearer grn_first'));
        $this->assertSame('whe_bbbbbbbbbbbbbb', $company->get(ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value));
        $this->assertSame('grn_second', $company->get(ConfigurationEnum::API_KEY->value));
    }

    public function testARefusedKeyFailsTheConnectionAndKeepsNothing(): void
    {
        Http::fake([
            self::ENDPOINTS_URL => Http::response(['code' => 'INVALID_API_KEY', 'message' => 'Invalid API key'], 401),
        ]);
        $company = $this->freshCompany();
        $this->receiver($company);

        try {
            $this->handler($company)->setup();
            $this->fail('A refused key must fail the connection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Invalid API key', $e->getMessage());
        }

        $this->assertNull($company->get(ConfigurationEnum::API_KEY->value));
        Http::assertSentCount(1);
    }

    public function testAPersonalKeyRegistersWithThePersonalScopes(): void
    {
        $this->fakeGranola(personalKey: true);
        $company = $this->freshCompany();
        $this->receiver($company);

        $this->assertTrue($this->handler($company, 'grn_personal')->setup());

        Http::assertSentCount(2);
        Http::assertSent(static fn (HttpRequest $request): bool => $request['scopes'] === ['personal', 'public']);
        $this->assertSame('whe_aaaaaaaaaaaaaa', $company->get(ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value));
        $this->assertSame('personal,public', $company->get(ConfigurationEnum::WEBHOOK_SCOPES->value));
        $this->assertSame('grn_personal', $company->get(ConfigurationEnum::API_KEY->value));
    }

    public function testDisconnectingDeletesTheEndpointAndTheSettings(): void
    {
        $this->fakeGranola();
        $company = $this->freshCompany();
        $receiver = $this->receiver($company);
        $handler = $this->handler($company);

        $handler->setup();
        $handler->saved(new IntegrationsCompany(['is_active' => true]));
        $this->assertNotNull($receiver->refresh()->configuration[ProcessOrchestratorSignalJob::DESTINATIONS] ?? null);

        $handler->removing(new IntegrationsCompany(['is_active' => true]));
        $handler->teardown();

        Http::assertSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/webhook-endpoints/whe_aaaaaaaaaaaaaa'));
        $this->assertNull($company->get(ConfigurationEnum::API_KEY->value));
        $this->assertNull($company->get(ConfigurationEnum::SIGNING_SECRET->value));
        $this->assertNull($company->get(ConfigurationEnum::WEBHOOK_ENDPOINT_ID->value));
        $this->assertNull($company->get(ConfigurationEnum::WEBHOOK_SCOPES->value));
        $this->assertNull($receiver->refresh()->configuration[ProcessOrchestratorSignalJob::DESTINATIONS] ?? null);
    }

    /**
     * Routing is set on the company's receivers, shared by every meeting source: Granola going off
     * must not switch it off under a Read.ai connection that is still active.
     */
    public function testSwitchingGranolaOffKeepsRoutingWhileReadAiIsConnected(): void
    {
        $this->fakeGranola();
        $company = $this->freshCompany();
        $receiver = $this->receiver($company);
        $handler = $this->handler($company);

        $readAi = Integrations::query()->where('name', 'read_ai')->where('apps_id', 0)->firstOrFail();

        IntegrationsCompany::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $company->getId(),
            'integrations_id' => $readAi->getId(),
            'region_id' => $handler->region->getId(),
            'status_id' => Status::where('slug', 'active')->where('apps_id', 0)->firstOrFail()->getId(),
            'is_active' => true,
        ]);

        $handler->setup();
        $handler->saved(new IntegrationsCompany(['is_active' => true]));
        $handler->activeChanged(new IntegrationsCompany(['is_active' => false]), false);

        $destinations = $receiver->refresh()->configuration[ProcessOrchestratorSignalJob::DESTINATIONS] ?? null;
        $this->assertNotNull($destinations);
    }
}
