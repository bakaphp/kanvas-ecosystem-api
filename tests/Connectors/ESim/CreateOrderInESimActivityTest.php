<?php

declare(strict_types=1);

namespace Tests\Connectors\ESim;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\ESim\Enums\ConfigurationEnum;
use Kanvas\Connectors\ESim\Enums\ProviderEnum;
use Kanvas\Connectors\ESim\WorkflowActivities\CreateOrderInESimActivity;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\ProductsTypes\Models\ProductsTypes;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Inventory\Variants\Models\VariantsAttributes;
use Kanvas\Regions\Models\Regions;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderItem;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Enums\StatusEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\StoredWorkflow;
use Mockery;
use Tests\TestCase;

final class CreateOrderInESimActivityTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'commerce', 'social', 'inventory', 'crm', 'workflow'];

    protected function tearDown(): void
    {
        // The activity sets this on the shared test user, and the Redis copy outlives the rollback.
        auth()->user()->del('coupon-sl5');

        parent::tearDown();
    }

    public function testAFailedEsimSaysWhichProviderVariantAndFile(): void
    {
        $app = app(Apps::class);
        $activity = $this->activity();

        $result = $activity->execute($this->order($app), $app, []);

        $this->assertSame(StatusEnum::FAILED, $activity->workflowStatus());
        $this->assertCount(1, $result);
        $this->assertSame('error', $result[0]['status']);
        $this->assertSame(ProviderEnum::E_SIM_GO->value, $result[0]['provider']);
        $this->assertSame('ESIM-99', $result[0]['variant']['sku']);
        $this->assertSame(1, $result[0]['esim_sequence']);
        $this->assertSame(ValidationException::class, $result[0]['exception']);
        $this->assertStringContainsString('has no esim_bundle_type attribute', $result[0]['response']);
        $this->assertStringStartsWith('src/Domains/Connectors/ESim/Services/OrderService.php:', $result[0]['file']);
    }

    /** Runs the operation without a configured integration, which is not what is under test. */
    private function activity(): CreateOrderInESimActivity
    {
        return new class (0, now()->toDateTimeString(), StoredWorkflow::make(), []) extends CreateOrderInESimActivity {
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
    }

    private function order(Apps $app): Order
    {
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

        $item = new OrderItem();
        $item->quantity = 1;
        $item->setRelation('variant', $this->variantWithoutBundle());
        $order->setRelation('items', collect([$item]));

        return $order;
    }

    private function variantWithoutBundle(): Variants
    {
        $productType = new ProductsTypes();
        $productType->name = 'local';
        $product = new Products();
        $product->setRelation('productType', $productType);

        $provider = new VariantsAttributes();
        $provider->setTranslation('value', 'en', ProviderEnum::E_SIM_GO->value);

        $variant = Mockery::mock(Variants::class)->makePartial();
        $variant->id = 99;
        $variant->sku = 'ESIM-99';
        $variant->name = 'Test plan';
        $variant->setRelation('product', $product);
        $variant->shouldReceive('getAttributeBySlug')->andReturn($provider);
        $variant->shouldReceive('getAttributeByName')->andReturnNull();

        return $variant;
    }
}
