<?php

declare(strict_types=1);

namespace Tests\Connectors\HubSpot;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Connectors\HubSpot\Actions\EnsureHubSpotEventsReceiverAction;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Enums\ConnectionConfigEnum;
use Kanvas\Connectors\HubSpot\Enums\SyncStateEnum;
use Kanvas\Connectors\HubSpot\Exceptions\HubSpotConnectionLostException;
use Kanvas\Connectors\HubSpot\Jobs\ProvisionHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\Jobs\ReconcileHubSpotConnectionJob;
use Kanvas\Connectors\HubSpot\Notifications\HubSpotDisconnectedNotification;
use Kanvas\Connectors\HubSpot\OAuth\HubSpotOAuthProvider;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnection;
use Kanvas\Connectors\HubSpot\Support\HubSpotConnections;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Rules\Models\Rule;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Connectors\HubSpot\Concerns\ConnectsHubSpot;
use Tests\TestCase;

/**
 * Serial: the tokens are company settings, which every process shares through Redis.
 */
#[Group('serial')]
final class HubSpotConnectionTest extends TestCase
{
    use ConnectsHubSpot;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'inventory', 'crm', 'social'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHubSpot();
    }

    protected function tearDown(): void
    {
        $this->tearDownHubSpot();
        parent::tearDown();
    }

    public function test_saving_prepares_the_consent_and_holds_the_row_back(): void
    {
        $saved = $this->saveHubSpot();
        $row = IntegrationsCompany::getById((int) $saved['id']);

        $this->assertNotNull($saved['oauth_url']);
        $this->assertSame(SyncStateEnum::AWAITING_CONSENT->value, $saved['sync_state']);
        $this->assertSame($this->statusId(StatusEnum::OFFLINE), $row->status_id);
        $this->assertSame(HubSpotOAuthProvider::PROVIDER, $row->getOAuthReceiver()->configuration['oauth_provider']);
        $this->assertSame(0, $this->hubSpotRules()->count());
    }

    public function test_the_consent_screen_asks_for_the_app_scopes_and_returns_to_the_shared_callback(): void
    {
        $url = new HubSpotOAuthProvider()->getAuthorizationUrl(
            $this->receiverOf($this->saveHubSpot()),
            $this->kanvasApp,
            new Request(),
            'the-nonce'
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://app.hubspot.com/oauth/authorize?', $url);
        $this->assertSame('kanvas-client', $query['client_id']);
        $this->assertSame('oauth crm.objects.deals.read', $query['scope']);
        $this->assertSame(HubSpotConnection::COMPANIES_SCOPE, $query['optional_scope']);
        $this->assertSame(ReceiverWebhook::sharedOAuthCallbackUrl(), $query['redirect_uri']);
        $this->assertSame('the-nonce', $query['state']);
    }

    public function test_an_app_with_its_own_hubspot_app_connects_through_it_without_the_server_one(): void
    {
        config(['services.hubspot.client_id' => null, 'services.hubspot.client_secret' => null]);
        $this->kanvasApp->set(ConfigurationEnum::CLIENT_ID->value, 'own-client');
        $this->kanvasApp->set(ConfigurationEnum::CLIENT_SECRET->value, 'own-secret');

        $url = new HubSpotOAuthProvider()->getAuthorizationUrl(
            $this->receiverOf($this->saveHubSpot()),
            $this->kanvasApp,
            new Request(),
            'the-nonce'
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('own-client', $query['client_id']);
        $this->assertSame('oauth crm.objects.deals.read', $query['scope']);
    }

    public function test_saving_without_a_hubspot_app_anywhere_says_where_to_set_one(): void
    {
        config(['services.hubspot.client_id' => null]);

        $this->saveHubSpotRequest()->assertGraphQLErrorMessage(
            'HubSpot is not configured for this app: set the app setting hubspot_client_id or services.hubspot.client_id on the server.'
        );
    }

    public function test_consent_sets_the_whole_connection_up_and_activates_it(): void
    {
        $row = $this->connectHubSpot(hubId: 4242);
        $config = $row->config;

        $this->assertSame(SyncStateEnum::SYNCED->value, $row->getSyncState());
        $this->assertSame($this->statusId(StatusEnum::ACTIVE), $row->status_id);
        $this->assertSame(4242, $config[ConnectionConfigEnum::HUB_ID->value]);
        $this->assertNotEmpty($config[ConnectionConfigEnum::WATERMARK->value]);
        $this->assertNotEmpty($config[ConnectionConfigEnum::DEFAULT_PIPELINE->value]);
        $this->assertTrue($this->company->isSecret(ConfigurationEnum::ACCESS_TOKEN->value));
        $this->assertTrue($this->company->isSecret(ConfigurationEnum::REFRESH_TOKEN->value));
        $this->assertSame('access-1', $this->tokens()->accessToken());
        $this->assertEqualsCanonicalizing(['open', 'won', 'lost'], array_keys((array) $this->company->get(ConfigurationEnum::STATUS_MAP->value)));
        $this->assertNotNull(new EnsureHubSpotEventsReceiverAction($row, $this->kanvasApp)->find());
        $this->assertGreaterThanOrEqual(7, $this->hubSpotRules()->count());
        Queue::assertPushed(ReconcileHubSpotConnectionJob::class);
    }

    public function test_saving_again_keeps_what_the_connection_learned(): void
    {
        $row = $this->connectHubSpot(hubId: 4242);

        $again = $this->saveHubSpot();
        $after = IntegrationsCompany::getById((int) $again['id']);

        $this->assertSame((string) $row->getId(), $again['id']);
        $this->assertSame(SyncStateEnum::SYNCED->value, $again['sync_state']);
        $this->assertSame(4242, $after->config[ConnectionConfigEnum::HUB_ID->value]);
        $this->assertSame($row->config[ConnectionConfigEnum::DEFAULT_PIPELINE->value], $after->config[ConnectionConfigEnum::DEFAULT_PIPELINE->value]);
        $this->assertSame($this->statusId(StatusEnum::ACTIVE), $after->status_id);
    }

    public function test_an_account_another_company_holds_is_refused(): void
    {
        $saved = $this->saveHubSpot();
        IntegrationsCompany::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId() + 1_000_000,
            'integrations_id' => HubSpotConnections::integration()->getId(),
            'status_id' => $this->statusId(StatusEnum::ACTIVE),
            'region_id' => $this->region->getId(),
            'config' => [ConnectionConfigEnum::HUB_ID->value => 4242],
        ]);
        $this->fakeHubSpot([
            'POST /oauth/2026-09/token' => ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'hub_id' => 4242, 'expires_in' => 1800],
        ]);

        try {
            new HubSpotOAuthProvider()->handleCallback($this->receiverOf($saved), $this->kanvasApp, new Request(['code' => 'the-code']));
            $this->fail('The consent should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('already connected to another Kanvas company', $e->getMessage());
        }

        $this->assertFalse($this->tokens()->hasConnection());
        $this->assertSame(SyncStateEnum::AWAITING_CONSENT->value, IntegrationsCompany::getById((int) $saved['id'])->getSyncState());
    }

    public function test_an_expired_token_is_refreshed_once(): void
    {
        $this->connectHubSpot();
        $this->company->set(ConfigurationEnum::TOKEN_EXPIRES_AT->value, (string) (time() - 1));
        $this->fakeHubSpot([
            'POST /oauth/2026-09/token' => ['access_token' => 'access-2', 'expires_in' => 1800],
        ]);

        $this->assertSame('access-2', $this->tokens()->accessToken());
        $this->assertSame('access-2', $this->tokens()->accessToken());

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'refresh-1');
        $this->assertSame('refresh-1', $this->company->get(ConfigurationEnum::REFRESH_TOKEN->value));
    }

    public function test_a_rejected_refresh_asks_for_a_reconnect_and_tells_whoever_connected_once(): void
    {
        Notification::fake();
        $row = $this->connectHubSpot();
        $this->company->set(ConfigurationEnum::TOKEN_EXPIRES_AT->value, (string) (time() - 1));
        $this->fakeHubSpot([
            'POST /oauth/2026-09/token' => fn () => Http::response([
                'error' => 'invalid_grant',
                'status' => 'BAD_REFRESH_TOKEN',
                'message' => 'refresh token is invalid, expired or revoked',
            ], 400),
        ]);

        foreach ([1, 2] as $attempt) {
            try {
                $this->tokens()->accessToken();
                $this->fail('A rejected refresh should stop the caller.');
            } catch (HubSpotConnectionLostException) {
            }
        }

        $row->refresh();
        $this->assertSame(SyncStateEnum::NEEDS_RECONNECT->value, $row->getSyncState());
        $this->assertSame($this->statusId(StatusEnum::FAILED), $row->status_id);
        Notification::assertSentTimes(HubSpotDisconnectedNotification::class, 1);
    }

    public function test_a_setup_that_gives_up_is_shown_as_failed(): void
    {
        $row = IntegrationsCompany::getById((int) $this->saveHubSpot()['id']);

        new ProvisionHubSpotConnectionJob(
            $row,
            $this->kanvasApp,
            auth()->user(),
            4242
        )->failed(new RuntimeException('HubSpot is down'));

        $row->refresh();
        $this->assertSame(SyncStateEnum::SETUP_FAILED->value, $row->getSyncState());
        $this->assertSame($this->statusId(StatusEnum::FAILED), $row->status_id);
    }

    public function test_disconnecting_uninstalls_the_app_and_drops_the_tokens(): void
    {
        $row = $this->connectHubSpot();
        $receiver = $row->getOAuthReceiver();
        $this->fakeHubSpot(['DELETE /appinstalls/2026-09/external-install' => fn () => Http::response(null, 204)]);

        $this->graphQL('mutation($id: ID!) { removeIntegrationCompany(id: $id) }', ['id' => $row->getId()])
            ->assertJson(['data' => ['removeIntegrationCompany' => true]]);

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), '/appinstalls/2026-09/external-install')
            && $request->hasHeader('Authorization', 'Bearer access-1'));
        $this->assertFalse($this->tokens()->hasConnection());
        $this->assertSame('', (string) $this->company->get(ConfigurationEnum::ACCESS_TOKEN->value));
        $this->assertTrue((bool) $receiver->refresh()->is_deleted);
    }

    public function test_disconnecting_still_works_when_hubspot_cannot_be_reached(): void
    {
        $row = $this->connectHubSpot();
        $this->fakeHubSpot(['DELETE /appinstalls/2026-09/external-install' => fn () => Http::response(['message' => 'unavailable'], 503)]);

        $this->graphQL('mutation($id: ID!) { removeIntegrationCompany(id: $id) }', ['id' => $row->getId()])
            ->assertJson(['data' => ['removeIntegrationCompany' => true]]);

        $this->assertFalse($this->tokens()->hasConnection());
    }

    private function hubSpotRules()
    {
        return Rule::query()
            ->where('companies_id', $this->company->getId())
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('name', 'like', 'HubSpot %')
            ->where('is_deleted', 0);
    }
}
