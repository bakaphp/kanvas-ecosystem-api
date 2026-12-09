<?php

declare(strict_types=1);

namespace Tests\Scribe\Purchasing;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\Actions\CreatePurchaseOrderAction;
use Kanvas\Scribe\Purchasing\Actions\UpdatePurchaseOrderAction;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrder as PurchaseOrderData;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Scribe\SalesOrders\Actions\CancelSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\CreatesTestSalesOrder;

class PurchaseOrderFromSalesOrderTest extends ScribeTestCase
{
    use CreatesTestSalesOrder;

    public function test_an_order_is_bought_for_a_sale_and_keeps_the_link_on_the_order_and_its_lines(): void
    {
        $sale = $this->saleWithLines();
        $saleLine = $sale->lines->first();

        $order = $this->createFor($sale, [$this->line($saleLine->id)]);

        $this->assertSame($sale->id, $order->sales_order_id);
        $this->assertTrue($order->salesOrder->is($sale));
        $this->assertSame($saleLine->id, $order->lines->first()->sales_order_line_id);
        $this->assertTrue($order->lines->first()->salesOrderLine->is($saleLine));
    }

    public function test_one_sale_can_have_several_orders_one_per_vendor(): void
    {
        $sale = $this->saleWithLines();
        $lines = $sale->lines;

        $first = $this->createFor($sale, [$this->line($lines[0]->id)], 'First Vendor');
        $second = $this->createFor($sale, [$this->line($lines[1]->id)], 'Second Vendor');

        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            $sale->purchaseOrders()->pluck('id')->all()
        );
    }

    public function test_a_line_may_be_bought_that_the_sale_does_not_have(): void
    {
        $sale = $this->saleWithLines();

        $order = $this->createFor($sale, [$this->line(null)]);

        $this->assertSame($sale->id, $order->sales_order_id);
        $this->assertNull($order->lines->first()->sales_order_line_id);
    }

    public function test_an_order_made_without_a_sale_has_no_link(): void
    {
        $order = $this->createFor(null, [$this->line(null)]);

        $this->assertNull($order->sales_order_id);
    }

    public function test_a_line_of_another_sale_is_refused(): void
    {
        $sale = $this->saleWithLines();
        $otherLine = $this->saleWithLines()->lines->first();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not on the sales order');

        $this->createFor($sale, [$this->line($otherLine->id)]);
    }

    public function test_a_sale_line_without_a_sale_is_refused(): void
    {
        $saleLine = $this->saleWithLines()->lines->first();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not on the sales order');

        $this->createFor(null, [$this->line($saleLine->id)]);
    }

    public function test_a_cancelled_sale_cannot_be_bought_for(): void
    {
        $sale = $this->saleWithLines();
        new CancelSalesOrderAction($sale, 'Customer withdrew')->execute();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cancelled');

        $this->createFor($sale->fresh(), [$this->line(null)]);
    }

    public function test_editing_the_order_keeps_the_sale_and_the_lines_links(): void
    {
        $sale = $this->saleWithLines();
        $saleLine = $sale->lines->first();
        $order = $this->createFor($sale, [$this->line($saleLine->id)]);

        $updated = new UpdatePurchaseOrderAction(
            $order,
            PurchaseOrderData::forUpdate(
                $order,
                $this->kanvasApp,
                static::$cachedUser,
                $this->company,
                ['notes' => 'Rush']
            ),
        )->execute();

        $this->assertSame($sale->id, $updated->sales_order_id);
        $this->assertSame($saleLine->id, $updated->lines->first()->sales_order_line_id);
    }

    public function test_replacing_the_lines_checks_them_against_the_orders_sale(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor($sale, [$this->line(null)]);
        $otherLine = $this->saleWithLines()->lines->first();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not on the sales order');

        PurchaseOrderData::forUpdate(
            $order,
            $this->kanvasApp,
            static::$cachedUser,
            $this->company,
            ['lines' => [$this->line($otherLine->id)]]
        );
    }

    private function saleWithLines(): SalesOrder
    {
        return $this->createAcceptedSalesOrder($this->seedTestOrganization('Sale Customer ' . uniqid()))
            ->load('lines');
    }

    /**
     * @return array<string, mixed>
     */
    private function line(?int $saleLineId): array
    {
        return [
            'description' => 'Pallet',
            'quantity' => 2,
            'unit_cost' => 15,
            'sales_order_line_id' => $saleLineId,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function createFor(?SalesOrder $sale, array $lines, string $vendorName = 'Test Vendor'): PurchaseOrder
    {
        $vendor = $this->seedTestOrganization($vendorName);

        return new CreatePurchaseOrderAction(
            PurchaseOrderData::fromMultiple(
                $this->kanvasApp,
                static::$cachedUser,
                $this->company,
                [
                    'vendor_id' => $vendor->getId(),
                    'sales_order_id' => $sale?->id,
                    'currency' => 'USD',
                    'lines' => $lines,
                ]
            )
        )->execute();
    }
}
