<?php

declare(strict_types=1);

namespace Tests\Connectors\ESim;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\ESim\Enums\ConfigurationEnum;
use Kanvas\Connectors\ESim\Enums\ProviderEnum;
use Kanvas\Connectors\ESim\WorkflowActivities\CreateOrderInESimActivity;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsAttributes;
use Kanvas\NervousSystem\Ledger\Jobs\AppendToLedgerJob;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Souk\Orders\Notifications\NewOrderNotification;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\StoredWorkflow;
use Mockery;
use Tests\TestCase;

final class ESimReadyEmailTest extends TestCase
{
    use DatabaseTransactions;

    private const string COUPON_FLAG = 'coupon-sl5';

    /** OrderService answers an unknown provider without a remote call, which stands in for a created eSim. */
    private const string WORKING_PROVIDER = 'NoRemoteCall';

    protected $connectionsToTransact = [null, 'ecosystem', 'commerce', 'social', 'inventory', 'crm', 'workflow'];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        // The order carries a mocked app, which a queued job cannot restore.
        Queue::fake([AppendToLedgerJob::class]);
        auth()->user()->del(self::COUPON_FLAG);
    }

    protected function tearDown(): void
    {
        // The Redis copy on the shared test user outlives the rollback.
        auth()->user()->del(self::COUPON_FLAG);

        parent::tearDown();
    }

    public function testNoEsimCreatedMeansNoReadyEmailAndNoCouponUsed(): void
    {
        $order = $this->order([ProviderEnum::E_SIM_GO->value]);

        $this->assertSame(StatusEnum::FAILED, $this->runActivity($order));

        Notification::assertNothingSent();
        $this->assertEmpty($order->user->get(self::COUPON_FLAG));
    }

    public function testACreatedEsimIsAnnouncedEvenWhenAnotherOneFailed(): void
    {
        $order = $this->order([self::WORKING_PROVIDER, ProviderEnum::E_SIM_GO->value]);

        $this->assertSame(StatusEnum::FAILED, $this->runActivity($order));

        Notification::assertSentToTimes($order->user, NewOrderNotification::class, 1);
        $this->assertNotEmpty($order->user->get(self::COUPON_FLAG));
    }

    /** Runs the operation without a configured integration, which is not what is under test. */
    private function runActivity(Order $order): ?StatusEnum
    {
        $activity = new class (0, now()->toDateTimeString(), new StoredWorkflow(), []) extends CreateOrderInESimActivity {
            public function executeIntegration(
                Model $entity,
                AppInterface $app,
                IntegrationsEnum $integration,
                callable $integrationOperation,
                array $additionalParams = [],
                ?Regions $region = null,
                ?Companies $company = null,
                bool $throwException = false
            ): array {
                return $integrationOperation(
                    $entity,
                    $app,
                    new IntegrationsCompany(),
                    $additionalParams
                );
            }
        };

        $activity->execute($order, app(Apps::class), ['send_email' => true]);

        return $activity->workflowStatus();
    }

    /**
     * @param list<string> $providers one order item per provider
     */
    private function order(array $providers): Order
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $order = Order::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();

        $configuredApp = Mockery::mock($app)->makePartial();
        $configuredApp->shouldReceive('get')->with(ConfigurationEnum::BASE_URL->value)->andReturn('https://esim.test');
        $configuredApp->shouldReceive('get')->with(ConfigurationEnum::APP_TOKEN->value)->andReturn('test-token');
        $order->setRelation('app', $configuredApp);
        $order->setRelation('items', collect($providers)->map($this->itemFor(...)));

        return $order;
    }

    /** Without its bundle attribute, an EsimGo variant fails before any remote call. */
    private function itemFor(string $provider): OrderItem
    {
        $product = Products::withoutSyncingToSearch(fn () => Products::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create());
        $stored = Variants::withoutSyncingToSearch(fn () => Variants::factory()
            ->withProductId($product->getId())
            ->create(['sku' => 'ESIM-' . uniqid()]));

        $productType = new ProductsTypes();
        $productType->name = 'local';
        $product->setRelation('productType', $productType);

        $attribute = new VariantsAttributes();
        $attribute->setTranslation('value', 'en', $provider);

        $variant = Mockery::mock(Variants::class)->makePartial();
        $variant->setRawAttributes($stored->getAttributes(), true);
        $variant->exists = true;
        $variant->setRelation('product', $product);
        $variant->shouldReceive('getAttributeBySlug')->andReturn($attribute);
        $variant->shouldReceive('getAttributeByName')->andReturnNull();

        $item = new OrderItem();
        $item->quantity = 1;
        $item->variant_id = $stored->getId();
        $item->setRelation('variant', $variant);

        return $item;
    }
}
