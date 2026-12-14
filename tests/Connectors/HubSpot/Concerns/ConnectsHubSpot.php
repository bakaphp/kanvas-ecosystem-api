<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot\Concerns;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Jobs\ReconcileHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\OAuth\HubSpotOAuthProvider;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Connectors\HubSpot\Support\HubSpotLink;
use Kanvas\Connectors\HubSpot\Support\HubSpotTokenStore;
use Kanvas\Intelligence\Agents\Neuron\RAG\Jobs\IndexKnowledgeJob;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Tests\GraphQL\Inventory\Traits\InventoryCases;

/**
 * A company connected to a fake HubSpot. HubSpot's API is faked by method and path; anything a test
 * didn't route answers 404, so an unexpected call shows up as a failure rather than a silent pass.
 */
trait ConnectsHubSpot
{
    use InventoryCases;

    protected Apps $kanvasApp;
    protected Companies $company;
    protected Regions $region;

    /** @var array<string, mixed> */
    protected array $hubSpotRoutes = [];

    protected function setUpHubSpot(): void
    {
        $user = auth()->user();
        $this->kanvasApp = app(Apps::class);
        $this->company = $user->getCurrentCompany();
        $this->region = $this->createDefaultRegion($this->company, $this->kanvasApp, $user);

        config([
            'services.hubspot.app_id' => '777',
            'services.hubspot.client_id' => 'kanvas-client',
            'services.hubspot.client_secret' => 'kanvas-secret',
            'services.hubspot.scopes' => 'oauth crm.objects.deals.read',
            'services.hubspot.optional_scopes' => 'crm.objects.companies.read',
            'services.hubspot.redirect_uri' => null,
        ]);

        $this->forgetHubSpot();

        // Held back: the reconciler setup queues runs on its own in its tests, and saving a lead
        // indexes it for the agents' knowledge, which calls an embeddings API these tests don't fake.
        Queue::fake([ReconcileHubSpotConnectionJob::class, IndexKnowledgeJob::class]);
    }

    protected function tearDownHubSpot(): void
    {
        $this->forgetHubSpot();
    }

    protected function forgetHubSpot(): void
    {
        foreach (ConfigurationEnum::companyKeys() as $key) {
            $this->company->del($key);
        }

        $appKeys = [
            ConfigurationEnum::OAUTH_RETURN_URL,
            ConfigurationEnum::APP_ID,
            ConfigurationEnum::CLIENT_ID,
            ConfigurationEnum::CLIENT_SECRET,
            ConfigurationEnum::APP_SCOPES,
            ConfigurationEnum::APP_OPTIONAL_SCOPES,
        ];

        foreach ($appKeys as $key) {
            $this->kanvasApp->del($key->value);
        }
    }

    /**
     * Saves the integration and completes the consent. Setup runs inline (the test queue is sync).
     *
     * @param array<string, mixed> $routes extra HubSpot routes the setup should see
     */
    protected function connectHubSpot(int $hubId = 4242, array $routes = []): IntegrationsCompany
    {
        $saved = $this->saveHubSpot();
        $this->fakeHubSpot([
            'POST /oauth/2026-09/token' => [
                'token_type' => 'bearer',
                'access_token' => 'access-1',
                'refresh_token' => 'refresh-1',
                'hub_id' => $hubId,
                'scopes' => ['oauth', 'crm.objects.deals.read'],
                'expires_in' => 1800,
            ],
            'GET /crm/v3/owners' => ['results' => []],
            'GET /crm/v3/pipelines/deals' => ['results' => [$this->defaultHubSpotPipeline()]],
            'POST /crm/v3/pipelines/deals' => fn () => Http::response(['message' => 'Your plan has no room for more pipelines'], 400),
            'POST /crm/v3/pipelines/deals/*/stages' => fn () => Http::response(['message' => 'No stage changes in tests'], 400),
            ...$routes,
        ]);

        new HubSpotOAuthProvider()->handleCallback($this->receiverOf($saved), $this->kanvasApp, new Request(['code' => 'the-code']));

        return IntegrationsCompany::getById((int) $saved['id']);
    }

    protected function hubSpotConnection(): HubSpotConnection
    {
        return HubSpotConnection::of(HubSpotConnections::forCompany($this->kanvasApp, $this->company));
    }

    /**
     * HubSpot's default deal pipeline: one open stage, closed won and closed lost.
     *
     * @return array<string, mixed>
     */
    protected function defaultHubSpotPipeline(): array
    {
        return [
            'id' => 'default',
            'label' => 'HubSpot Sales ' . Str::random(6),
            'displayOrder' => 0,
            'stages' => [
                ['id' => 'appointmentscheduled', 'label' => 'Appointment scheduled', 'displayOrder' => 0, 'metadata' => ['isClosed' => 'false', 'probability' => '0.2']],
                ['id' => 'closedwon', 'label' => 'Closed won', 'displayOrder' => 1, 'metadata' => ['isClosed' => 'true', 'probability' => '1.0']],
                ['id' => 'closedlost', 'label' => 'Closed lost', 'displayOrder' => 2, 'metadata' => ['isClosed' => 'true', 'probability' => '0.0']],
            ],
        ];
    }

    /**
     * Replaces the routes in one go (a fresh client: Http::fake() stubs accumulate otherwise). A route
     * is "METHOD path-pattern"; its value is a body (answered 200) or a closure returning a response.
     *
     * @param array<string, mixed> $routes
     */
    protected function fakeHubSpot(array $routes): void
    {
        $this->hubSpotRoutes = $routes;
        Http::swap(new HttpFactory());
        Http::fake(function (HttpRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            foreach ($this->hubSpotRoutes as $route => $response) {
                [$method, $pattern] = explode(' ', $route, 2);

                if ($request->method() === $method && Str::is($pattern, $path)) {
                    return is_callable($response) ? $response($request) : Http::response($response);
                }
            }

            return Http::response(['message' => 'Not faked: ' . $request->method() . ' ' . $path], 404);
        });
    }

    /**
     * The links of the account the test connected (each test class declares its HUB).
     */
    protected function links(): HubSpotLink
    {
        return new HubSpotLink(static::HUB, $this->company);
    }

    protected function tokens(): HubSpotTokenStore
    {
        return new HubSpotTokenStore($this->company, $this->kanvasApp);
    }

    protected function receiverOf(array $saved): ReceiverWebhook
    {
        return IntegrationsCompany::getById((int) $saved['id'])->getOAuthReceiver();
    }

    /**
     * @return array{id: string, oauth_url: string|null, sync_state: string|null, sync_issues: list<string>}
     */
    protected function saveHubSpot(): array
    {
        return $this->graphQLData($this->saveHubSpotRequest(), 'integrationCompany');
    }

    protected function saveHubSpotRequest(): TestResponse
    {
        return $this->graphQL('
            mutation($input: IntegrationsCompaniesInput!) {
                integrationCompany(input: $input) {
                    id
                    oauth_url
                    sync_state
                    sync_issues
                }
            }
        ', [
            'input' => [
                'integration' => ['id' => HubSpotConnections::integration()->getId()],
                'region' => ['id' => $this->region->getId()],
                'company_id' => $this->company->getId(),
                'config' => [],
            ],
        ]);
    }

    protected function statusId(StatusEnum $status): int
    {
        return Status::where('slug', $status->value)
            ->where('apps_id', 0)
            ->firstOrFail()
            ->getId();
    }
}
