<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\CMLink;

use Kanvas\Connectors\CMLink\Actions\CreateEsimOrderAction;
use Kanvas\Connectors\CMLink\Services\CustomerService;
use Kanvas\Connectors\CMLink\Services\OrderService;
use Kanvas\Connectors\ESim\Exceptions\ESimProviderException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Souk\Orders\Models\Order;
use Tests\TestCase;

final class CreateEsimOrderActionTest extends TestCase
{
    public function testThrowsValidationExceptionWhenCmLinkReturnsNoEsimData(): void
    {
        $action = $this->actionWithEsimInfo([
            'code' => '1007002',
            'description' => 'ICCID does not exist',
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('ICCID does not exist');

        $action->execute();
    }

    public function testThrowsValidationExceptionWhenDownloadUrlIsMissing(): void
    {
        $action = $this->actionWithEsimInfo([
            'code' => '0000000',
            'data' => ['state' => 'Released'],
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('CMLink returned no eSim info for ICCID');

        $action->execute();
    }

    public function testARejectedOrderKeepsWhatCmLinkWasAskedAndWhatItAnswered(): void
    {
        $reply = ['code' => '1009999', 'description' => 'The card was not queried'];

        try {
            $this->placeOrder($reply);
            $this->fail('A rejected order must throw');
        } catch (ESimProviderException $e) {
            $this->assertSame(
                'CMLink rejected the order for ICCID 8910000000000000000 (code 1009999): The card was not queried',
                $e->getMessage()
            );
            $this->assertSame('1009999', $e->providerCode());
            $this->assertSame($reply, $e->response);
            $this->assertSame([
                'thirdOrderId' => '1234',
                'ICCID' => '8910000000000000000',
                'dataBundleId' => 'BUNDLE-1',
            ], $e->request);
        }
    }

    public function testAReplyWithoutCodeOrDescriptionIsStillARejection(): void
    {
        $this->expectException(ESimProviderException::class);
        $this->expectExceptionMessage('(code none): no description');

        $this->placeOrder([]);
    }

    private function placeOrder(array $reply): void
    {
        $orderService = new class ($reply) extends OrderService {
            public function __construct(private array $reply)
            {
            }

            public function createOrder(
                string $thirdOrderId,
                string $iccid,
                int $quantity,
                string $dataBundleId,
                string $activeDate,
                int $isRefuel = 1,
            ): array {
                return $this->reply;
            }
        };

        new class ($orderService) extends CreateEsimOrderAction {
            public function __construct(OrderService $orderService)
            {
                $this->orderService = $orderService;
                $this->variantSkuIsBundleId = 'BUNDLE-1';
            }

            public function place(): void
            {
                $order = new Order();
                $order->order_number = 1234;
                $order->created_at = now();

                $this->placeCmLinkOrder($order, '8910000000000000000');
            }
        }->place();
    }

    private function actionWithEsimInfo(array $esimInfo): CreateEsimOrderAction
    {
        $customerService = new class ($esimInfo) extends CustomerService {
            public function __construct(private array $esimInfo)
            {
            }

            public function getEsimInfo(string $iccid): array
            {
                return $this->esimInfo;
            }
        };

        return new class ($customerService) extends CreateEsimOrderAction {
            public function __construct(CustomerService $customerService)
            {
                $this->customerService = $customerService;
                $this->order = new Order();
                $this->availableVariant = new Variants();
                $this->availableVariant->sku = '8910000000000000000';
            }

            protected function validateOrder(): void
            {
            }

            protected function processNewOrder(): void
            {
            }
        };
    }
}
