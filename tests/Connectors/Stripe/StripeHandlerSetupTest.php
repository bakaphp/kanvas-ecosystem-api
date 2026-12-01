<?php

declare(strict_types=1);

namespace Tests\Connectors\Stripe;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Stripe\Actions\RegisterStripeWebhookAction;
use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Connectors\Stripe\Enums\StripeWebhookEnum;
use Kanvas\Connectors\Stripe\Handlers\StripeHandler;
use Kanvas\Connectors\Stripe\Webhooks\CashierStripeWebhookJob;
use Kanvas\Connectors\Stripe\Webhooks\StripePaymentLinkWebhookJob;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Models\WorkflowAction;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Stripe\StripeClient;
use Stripe\WebhookEndpoint;
use Tests\Connectors\Stripe\Fakes\FakeStripeClient;
use Tests\TestCase;

/**
 * Serial: setup writes app and company settings, which go to Redis and never roll back.
 */
#[Group('serial')]
final class StripeHandlerSetupTest extends TestCase
{
    private const string COMPANY_KEY = 'sk_test_handler_company';

    private Apps $kanvasApp;
    private Companies $company;
    private FakeStripeClient $stripe;
    private mixed $originalAppKey;
    private mixed $originalCompanyKey;
    private mixed $originalAppWebhookSecret;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();
        $this->stripe = new FakeStripeClient();
        $this->originalAppKey = $this->kanvasApp->get(ConfigurationEnum::STRIPE_SECRET_KEY->value);
        $this->originalCompanyKey = $this->company->get(ConfigurationEnum::STRIPE_SECRET_KEY->value);
        $this->originalAppWebhookSecret = $this->kanvasApp->get(ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value);

        $this->company->del(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value);
        $this->kanvasApp->del(ConfigurationEnum::CASHIER_RECEIVER_ID->value);

        foreach ([StripePaymentLinkWebhookJob::class, CashierStripeWebhookJob::class] as $jobClass) {
            WorkflowAction::firstOrCreate(['model_name' => $jobClass], ['name' => class_basename($jobClass)]);
        }
    }

    protected function tearDown(): void
    {
        $this->restore($this->kanvasApp, ConfigurationEnum::STRIPE_SECRET_KEY, $this->originalAppKey);
        $this->restore($this->company, ConfigurationEnum::STRIPE_SECRET_KEY, $this->originalCompanyKey);
        $this->restore($this->kanvasApp, ConfigurationEnum::STRIPE_WEBHOOK_SECRET, $this->originalAppWebhookSecret);
        $this->company->del(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value);
        $this->company->del(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value);
        $this->kanvasApp->del(ConfigurationEnum::CASHIER_RECEIVER_ID->value);

        parent::tearDown();
    }

    public function testSetupRegistersThePaymentLinkWebhookOnTheCompanysAccount(): void
    {
        $this->queueEndpoint('we_setup');
        $handler = $this->handler(['stripe_secret_key' => self::COMPANY_KEY, 'invoice_receipts' => true]);

        $this->assertTrue($handler->setup());

        $call = $this->stripe->getWebhookEndpoints()->getCalls('create')[0]['params'];
        $this->assertSame(StripeWebhookEnum::PAYMENT_LINK->events(), $call['enabled_events']);
        $this->assertSame([StripeWebhookEnum::PAYMENT_LINK], $handler->registered);
        $this->assertNotEmpty($this->company->get(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value));
        $this->assertTrue((bool) $this->company->get(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value));
    }

    public function testTheAppsOwnCompanyAlsoRegistersCashier(): void
    {
        $this->queueEndpoint('we_setup_links');
        $this->queueEndpoint('we_setup_cashier');
        $handler = $this->handler(['stripe_secret_key' => self::COMPANY_KEY], isAppCompany: true);

        $handler->setup();

        $this->assertSame([StripeWebhookEnum::PAYMENT_LINK, StripeWebhookEnum::CASHIER], $handler->registered);
        $this->assertNotEmpty($this->kanvasApp->get(ConfigurationEnum::CASHIER_RECEIVER_ID->value));
    }

    public function testTheSetupFormsTextFalseLeavesReceiptsOff(): void
    {
        $this->queueEndpoint('we_setup_off');

        $this->handler(['stripe_secret_key' => self::COMPANY_KEY, 'invoice_receipts' => 'false'])->setup();

        $this->assertFalse((bool) $this->company->get(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value));
    }

    public function testSetupSucceedsWhenStripeRefusesTheWebhook(): void
    {
        $this->stripe->getWebhookEndpoints()->queueResponse('create', new RuntimeException('restricted key'));

        $this->assertTrue($this->handler(['stripe_secret_key' => self::COMPANY_KEY])->setup());

        $this->assertSame(self::COMPANY_KEY, $this->company->get(ConfigurationEnum::STRIPE_SECRET_KEY->value));
        $this->assertEmpty($this->company->get(ConfigurationEnum::PAYMENT_LINK_RECEIVER_ID->value));
        $this->assertEmpty($this->company->get(ConfigurationEnum::STRIPE_INVOICE_RECEIPTS->value));
    }

    private function handler(array $data, bool $isAppCompany = false): StripeHandler
    {
        $region = Regions::firstWhere('apps_id', $this->kanvasApp->getId()) ?? Regions::firstOrFail();

        return new class (
            $this->kanvasApp,
            $this->company,
            $region,
            $data,
            $this->stripe,
            $isAppCompany
        ) extends StripeHandler {
            /** @var array<StripeWebhookEnum> */
            public array $registered = [];

            public function __construct(
                Apps $app,
                Companies $company,
                Regions $region,
                array $data,
                private StripeClient $stripe,
                private bool $appCompany
            ) {
                parent::__construct($app, $company, $region, $data);
            }

            protected function validateSecretKey(string $secretKey): void
            {
            }

            protected function isAppCompany(): bool
            {
                return $this->appCompany;
            }

            protected function webhookAction(StripeWebhookEnum $webhook): RegisterStripeWebhookAction
            {
                $this->registered[] = $webhook;

                return new RegisterStripeWebhookAction(
                    $webhook,
                    $this->app,
                    $this->company,
                    $this->stripe
                );
            }
        };
    }

    private function queueEndpoint(string $id): void
    {
        $this->stripe->getWebhookEndpoints()->queueResponse(
            'create',
            WebhookEndpoint::constructFrom(['id' => $id, 'secret' => 'whsec_' . $id]),
        );
    }

    private function restore(Apps|Companies $owner, ConfigurationEnum $key, mixed $original): void
    {
        $original === null ? $owner->del($key->value) : $owner->set($key->value, $original);
    }
}
