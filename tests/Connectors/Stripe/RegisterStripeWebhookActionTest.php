<?php

declare(strict_types=1);

namespace Tests\Connectors\Stripe;

use Illuminate\Http\Request;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Stripe\Actions\RegisterStripeWebhookAction;
use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Connectors\Stripe\Enums\StripeWebhookEnum;
use Kanvas\Connectors\Stripe\Support\StripeAccount;
use Kanvas\Connectors\Stripe\Webhooks\CashierStripeWebhookJob;
use Kanvas\Connectors\Stripe\Webhooks\StripePaymentLinkWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;
use Laravel\Cashier\Cashier;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Stripe\WebhookEndpoint;
use Tests\Connectors\Stripe\Fakes\FakeStripeClient;
use Tests\TestCase;

/**
 * Serial: it writes app and company settings, which go to Redis and never roll back.
 */
#[Group('serial')]
final class RegisterStripeWebhookActionTest extends TestCase
{
    private Apps $kanvasApp;
    private Companies $company;
    private FakeStripeClient $stripe;
    private mixed $originalCompanyKey;
    private mixed $originalAppKey;
    private mixed $originalAppWebhookSecret;

    /** @var array<int> */
    private array $hiddenCashierReceiverIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();
        $this->stripe = new FakeStripeClient();
        $this->originalCompanyKey = $this->company->get(ConfigurationEnum::STRIPE_SECRET_KEY->value);
        $this->originalAppKey = $this->kanvasApp->get(ConfigurationEnum::STRIPE_SECRET_KEY->value);
        $this->originalAppWebhookSecret = $this->kanvasApp->get(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value);

        $this->kanvasApp->del(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value);
        $this->company->del(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value);
        $this->kanvasApp->del(ConfigurationEnum::CASHIER_RECEIVER_ID->value);

        WorkflowAction::firstOrCreate(
            ['model_name' => StripePaymentLinkWebhookJob::class],
            ['name' => 'StripePaymentLinkWebhookJob'],
        );
        WorkflowAction::firstOrCreate(
            ['model_name' => CashierStripeWebhookJob::class],
            ['name' => 'CashierStripeWebhookJob'],
        );
    }

    protected function tearDown(): void
    {
        $this->originalCompanyKey === null
            ? $this->company->del(ConfigurationEnum::STRIPE_SECRET_KEY->value)
            : $this->company->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, $this->originalCompanyKey);
        $this->originalAppKey === null
            ? $this->kanvasApp->del(ConfigurationEnum::STRIPE_SECRET_KEY->value)
            : $this->kanvasApp->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, $this->originalAppKey);
        $this->originalAppWebhookSecret === null
            ? $this->kanvasApp->del(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value)
            : $this->kanvasApp->set(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value, $this->originalAppWebhookSecret);
        $this->kanvasApp->del(ConfigurationEnum::CASHIER_RECEIVER_ID->value);

        ReceiverWebhook::whereIn('id', $this->hiddenCashierReceiverIds)->update(['is_deleted' => 0]);

        parent::tearDown();
    }

    public function testRegistersTheEndpointAndKeepsItsSecretOnTheReceiver(): void
    {
        $this->queueEndpoint('we_company', 'whsec_company');

        $receiver = $this->register(sharedAppAccount: false);

        $call = $this->stripe->getWebhookEndpoints()->getCalls('create')[0]['params'];
        $this->assertSame($receiver->getUrl(), $call['url']);
        $this->assertSame(['checkout.session.completed', 'invoice.paid'], $call['enabled_events']);
        $this->assertArrayNotHasKey('api_version', $call);

        $this->assertSame('whsec_company', $receiver->configuration[ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value]);
        $this->assertSame('we_company', $receiver->configuration[ConfigurationEnum::STRIPE_WEBHOOK_ENDPOINT_ID->value]);
        $this->assertFalse($receiver->configuration[ConfigurationEnum::STRIPE_SHARED_APP_ACCOUNT->value]);
        $this->assertSame($this->company->getId(), $receiver->companies_id);
        $this->assertEquals($receiver->getId(), $this->company->get(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value));
    }

    public function testRegistersOnlyOncePerStripeAccount(): void
    {
        $this->queueEndpoint('we_once', 'whsec_once');

        $first = $this->register(sharedAppAccount: false);
        $second = $this->register(sharedAppAccount: false);

        $this->assertSame($first->getId(), $second->getId());
        $this->assertCount(1, $this->stripe->getWebhookEndpoints()->getCalls('create'));
        $this->assertSame([], $this->stripe->getWebhookEndpoints()->getCalls('update'));
    }

    public function testAnEndpointRegisteredBeforeReceiptsIsSubscribedToInvoicePaidInPlace(): void
    {
        $this->queueEndpoint('we_legacy', 'whsec_legacy');
        $receiver = $this->register(sharedAppAccount: false);
        $configuration = $receiver->configuration;
        unset($configuration[ConfigurationEnum::STRIPE_WEBHOOK_EVENTS->value]);
        $receiver->configuration = $configuration;
        $receiver->saveOrFail();
        $this->stripe->getWebhookEndpoints()
            ->queueResponse('update', WebhookEndpoint::constructFrom(['id' => 'we_legacy']));

        $upgraded = $this->register(sharedAppAccount: false);

        $events = StripeWebhookEnum::PAYMENT_LINK->events();
        $update = $this->stripe->getWebhookEndpoints()->getCalls('update')[0]['params'];
        $this->assertSame(['id' => 'we_legacy', 'enabled_events' => $events], $update);
        $this->assertSame('whsec_legacy', $upgraded->configuration[ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value]);
        $this->assertSame($events, $upgraded->configuration[ConfigurationEnum::STRIPE_WEBHOOK_EVENTS->value]);
    }

    public function testSharedAppAccountIsRegisteredOnTheApp(): void
    {
        $this->queueEndpoint('we_app', 'whsec_app');

        $receiver = $this->register(sharedAppAccount: true);

        $this->assertTrue($receiver->configuration[ConfigurationEnum::STRIPE_SHARED_APP_ACCOUNT->value]);
        $this->assertSame($this->company->getId(), $receiver->companies_id);
        $this->assertEquals($receiver->getId(), $this->kanvasApp->get(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value));
        $this->assertEmpty($this->company->get(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value));
    }

    public function testCashierRegistersOnTheAppAccountPinnedToCashiersApiVersion(): void
    {
        $this->hideLiveCashierReceivers();
        $this->kanvasApp->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, 'sk_test_app_account');
        $this->company->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, 'sk_test_company_account');
        $this->queueEndpoint('we_cashier', 'whsec_cashier');

        $receiver = $this->registerCashier();

        $call = $this->stripe->getWebhookEndpoints()->getCalls('create')[0]['params'];
        $this->assertSame(StripeWebhookEnum::CASHIER->events(), $call['enabled_events']);
        $this->assertSame(Cashier::STRIPE_VERSION, $call['api_version']);
        $this->assertSame('whsec_cashier', $this->kanvasApp->get(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value));
        $this->assertTrue($receiver->configuration[ConfigurationEnum::STRIPE_SHARED_APP_ACCOUNT->value]);
        $this->assertEquals($receiver->getId(), $this->kanvasApp->get(ConfigurationEnum::CASHIER_RECEIVER_ID->value));
        $this->assertTrue(CashierStripeWebhookJob::authenticateRequest($this->signedRequest('whsec_cashier'), $receiver));
    }

    public function testASecretOnACashierReceiversConfigurationIsNotTrusted(): void
    {
        $this->hideLiveCashierReceivers();
        $this->queueEndpoint('we_cashier_trust', 'whsec_app_owned');
        $receiver = $this->registerCashier();
        $this->assertArrayNotHasKey(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value, $receiver->configuration);

        $receiver->configuration = [
            ...$receiver->configuration,
            ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value => 'whsec_planted',
        ];
        $receiver->saveOrFail();

        $this->assertFalse(CashierStripeWebhookJob::authenticateRequest($this->signedRequest('whsec_planted'), $receiver));
    }

    public function testAnInactiveHandMadeCashierReceiverIsNotAdopted(): void
    {
        $this->hideLiveCashierReceivers();
        $this->handMadeCashierReceiver(['is_active' => false]);
        $this->queueEndpoint('we_cashier_fresh', 'whsec_cashier_fresh');

        $receiver = $this->registerCashier();

        $this->assertCount(1, $this->stripe->getWebhookEndpoints()->getCalls('create'));
        $this->assertTrue((bool) $receiver->is_active);
    }

    public function testAHandMadeCashierReceiverIsAdoptedInsteadOfDeliveringEveryEventTwice(): void
    {
        $handMade = $this->handMadeCashierReceiver();

        $receiver = $this->registerCashier();

        $this->assertSame([], $this->stripe->getWebhookEndpoints()->getCalls('create'));
        $this->assertSame([], $this->stripe->getWebhookEndpoints()->getCalls('update'));
        $this->assertLessThanOrEqual($handMade->getId(), $receiver->getId());
        $this->assertEquals($receiver->getId(), $this->kanvasApp->get(ConfigurationEnum::CASHIER_RECEIVER_ID->value));
    }

    public function testACompanyKeyIsItsOwnStripeAccount(): void
    {
        $this->company->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, 'sk_test_company_account');

        $account = StripeAccount::resolve($this->kanvasApp, $this->company);

        $this->assertFalse($account->sharedAppAccount);
        $this->assertSame('sk_test_company_account', $account->client()->getApiKey());
    }

    public function testACompanyWithoutAKeySharesTheAppAccount(): void
    {
        $this->company->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, '  ');

        $account = StripeAccount::resolve($this->kanvasApp, $this->company);

        $this->assertTrue($account->sharedAppAccount);
        $this->assertSame($this->kanvasApp->get(ConfigurationEnum::STRIPE_SECRET_KEY->value), $account->secretKey);
    }

    public function testStripeFailureLeavesNoReceiverBehind(): void
    {
        $this->stripe->getWebhookEndpoints()->queueResponse('create', new RuntimeException('Stripe is down'));
        $liveReceivers = $this->livePaymentLinkReceivers();

        try {
            $this->register(sharedAppAccount: false);
            $this->fail('Expected the Stripe failure to propagate');
        } catch (RuntimeException) {
        }

        $this->assertEmpty($this->company->get(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value));
        $this->assertSame($liveReceivers, $this->livePaymentLinkReceivers());
    }

    private function livePaymentLinkReceivers(): int
    {
        return ReceiverWebhook::where('companies_id', $this->company->getId())
            ->where('name', 'Stripe Payment Link Webhook')
            ->notDeleted()
            ->count();
    }

    private function register(bool $sharedAppAccount): ReceiverWebhook
    {
        $sharedAppAccount
            ? $this->company->del(ConfigurationEnum::STRIPE_SECRET_KEY->value)
            : $this->company->set(ConfigurationEnum::STRIPE_SECRET_KEY->value, 'sk_test_company_account');

        return new RegisterStripeWebhookAction(
            StripeWebhookEnum::PAYMENT_LINK,
            $this->kanvasApp,
            $this->company,
            $this->stripe
        )->execute();
    }

    private function handMadeCashierReceiver(array $attributes = []): ReceiverWebhook
    {
        return ReceiverWebhook::factory()
            ->app($this->kanvasApp->getId())
            ->user(auth()->user()->getId())
            ->company($this->company->getId())
            ->create([
                'action_id' => WorkflowAction::where('model_name', CashierStripeWebhookJob::class)
                    ->firstOrFail()
                    ->getId(),
                'configuration' => [],
                'is_active' => true,
                ...$attributes,
            ]);
    }

    private function signedRequest(string $secret): Request
    {
        $payload = (string) json_encode(['id' => 'evt_cashier', 'type' => 'customer.subscription.updated']);
        $timestamp = time();
        $signature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        return Request::create(
            '/',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature],
            $payload
        );
    }

    private function registerCashier(): ReceiverWebhook
    {
        return new RegisterStripeWebhookAction(
            StripeWebhookEnum::CASHIER,
            $this->kanvasApp,
            $this->company,
            $this->stripe
        )->execute();
    }

    /**
     * Test rows are not rolled back, so other Cashier tests leave receivers on this app that would be adopted.
     */
    private function hideLiveCashierReceivers(): void
    {
        $query = ReceiverWebhook::query()
            ->fromApp($this->kanvasApp->getId())
            ->whereIn('action_id', WorkflowAction::where('model_name', CashierStripeWebhookJob::class)->pluck('id'))
            ->notDeleted();

        $this->hiddenCashierReceiverIds = $query->pluck('id')->all();
        $query->update(['is_deleted' => 1]);
    }

    private function queueEndpoint(string $id, string $secret): void
    {
        $this->stripe->getWebhookEndpoints()->queueResponse(
            'create',
            WebhookEndpoint::constructFrom(['id' => $id, 'secret' => $secret]),
        );
    }
}
