<?php

declare(strict_types=1);

namespace Tests\Connectors\ESim;

use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Kanvas\Connectors\VentaMobile\Actions\CreateEsimOrderAction;
use Kanvas\Connectors\VentaMobile\Services\ESimService;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Souk\Orders\Models\Order;
use Mockery;
use Tests\TestCase;

final class VentaMobileRefuelFailureTest extends TestCase
{
    public function testAProviderOutageOnARefuelKeepsTheHttpFailure(): void
    {
        $outage = new ServerException(
            'Service unavailable',
            new Request('GET', '/services'),
            new Response(503)
        );
        $service = Mockery::mock(ESimService::class);
        $service->shouldReceive('getServiceByIccid')->once()->andThrow($outage);

        $action = new class ($service) extends CreateEsimOrderAction {
            public function __construct(ESimService $service)
            {
                $this->eSimService = $service;
                $this->order = new Order();
                $this->order->metadata = ['target_iccid' => '891'];
            }

            public function refuel(): void
            {
                $this->processRefuelOrder();
            }

            protected function findOrderByIccid(string $iccid): ?Order
            {
                return new Order();
            }

            protected function findVariantByIccid(Order $parentOrder, string $iccid): ?Variants
            {
                $variant = Mockery::mock(Variants::class)->makePartial();
                $variant->shouldReceive('getAttributeBySlug')->andReturnNull();

                return $variant;
            }
        };

        $this->expectExceptionObject($outage);

        $action->refuel();
    }
}
