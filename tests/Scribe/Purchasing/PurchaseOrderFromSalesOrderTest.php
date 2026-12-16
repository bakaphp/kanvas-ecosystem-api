<?php

declare(strict_types=1);

namespace Tests\Scribe\Purchasing;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\Actions\CreatePurchaseOrderAction;
use Kanvas\Scribe\Purchasing\Actions\UpdatePurchaseOrderAction;
use Kanvas\Scribe\Purchasing\DataTransferObject\PurchaseOrder as PurchaseOrderData;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderStatusEnum;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Scribe\SalesOrders\Actions\CancelSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Actions\UpdateSalesOrderAction;
use Kanvas\Scribe\SalesOrders\DataTransferObject\SalesOrder as SalesOrderData;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\SalesOrders\Models\SalesOrderLine;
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

    public function test_only_an_open_sale_can_be_bought_for(): void
    {
        $open = [
            SalesOrderStatusEnum::RECEIVED,
            SalesOrderStatusEnum::CONFIRMED,
            SalesOrderStatusEnum::ACCEPTED,
        ];

        foreach (SalesOrderStatusEnum::cases() as $status) {
            $this->assertSame(in_array($status, $open, true), $status->canBeBoughtFor(), $status->value);
        }
    }

    public function test_a_closed_sale_cannot_be_bought_for(): void
    {
        $sale = $this->saleWithStatus(SalesOrderStatusEnum::CLOSED);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('closed sales order cannot be bought for');

        $this->createFor($sale, [$this->line(null)]);
    }

    public function test_a_returned_sale_cannot_be_bought_for(): void
    {
        $sale = $this->saleWithStatus(SalesOrderStatusEnum::RETURNED);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('returned sales order cannot be bought for');

        $this->createFor($sale, [$this->line(null)]);
    }

    public function test_replacing_the_lines_is_refused_once_the_orders_sale_is_closed(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor($sale, [$this->line(null)]);
        $this->saleWithStatus(SalesOrderStatusEnum::CLOSED, $sale);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('closed sales order cannot be bought for');

        $this->update($order->fresh(), ['lines' => [$this->line(null)]]);
    }

    public function test_the_notes_of_an_order_can_still_be_edited_once_its_sale_is_closed(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor($sale, [$this->line(null)]);
        $this->saleWithStatus(SalesOrderStatusEnum::CLOSED, $sale);

        $updated = $this->update($order->fresh(), ['notes' => 'Vendor called']);

        $this->assertSame('Vendor called', $updated->notes);
        $this->assertSame($sale->id, $updated->sales_order_id);
    }

    public function test_a_draft_with_no_sale_takes_one_and_its_lines_are_checked_against_it(): void
    {
        $sale = $this->saleWithLines();
        $saleLine = $sale->lines->first();
        $order = $this->createFor(null, [$this->line(null)]);

        $updated = $this->update($order, [
            'sales_order_id' => $sale->id,
            'lines' => [$this->line($saleLine->id)],
        ]);

        $this->assertSame($sale->id, $updated->sales_order_id);
        $this->assertSame($saleLine->id, $updated->lines->first()->sales_order_line_id);
    }

    public function test_a_draft_with_no_sale_takes_one_without_touching_its_lines(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor(null, [$this->line(null)]);

        $updated = $this->update($order, ['sales_order_id' => $sale->id]);

        $this->assertSame($sale->id, $updated->sales_order_id);
        $this->assertCount(1, $updated->lines);
    }

    public function test_the_line_of_another_sale_is_refused_when_a_sale_is_attached(): void
    {
        $sale = $this->saleWithLines();
        $otherLine = $this->saleWithLines()->lines->first();
        $order = $this->createFor(null, [$this->line(null)]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not on the sales order');

        $this->update($order, [
            'sales_order_id' => $sale->id,
            'lines' => [$this->line($otherLine->id)],
        ]);
    }

    public function test_a_closed_sale_cannot_be_attached_to_a_draft(): void
    {
        $sale = $this->saleWithStatus(SalesOrderStatusEnum::CLOSED);
        $order = $this->createFor(null, [$this->line(null)]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('closed sales order cannot be bought for');

        $this->update($order, ['sales_order_id' => $sale->id]);
    }

    public function test_a_sale_already_set_cannot_be_changed(): void
    {
        $order = $this->createFor($this->saleWithLines(), [$this->line(null)]);
        $other = $this->saleWithLines();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('set once');

        $this->update($order, ['sales_order_id' => $other->id]);
    }

    public function test_a_sale_already_set_cannot_be_cleared(): void
    {
        $order = $this->createFor($this->saleWithLines(), [$this->line(null)]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('set once');

        $this->update($order, ['sales_order_id' => null]);
    }

    public function test_sending_the_same_sale_again_changes_nothing(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor($sale, [$this->line(null)]);

        $updated = $this->update($order, ['sales_order_id' => $sale->id, 'notes' => 'Same sale']);

        $this->assertSame($sale->id, $updated->sales_order_id);
        $this->assertSame('Same sale', $updated->notes);
    }

    public function test_a_sale_set_by_another_edit_meanwhile_is_not_replaced(): void
    {
        $first = $this->saleWithLines();
        $second = $this->saleWithLines();
        $order = $this->createFor(null, [$this->line(null)]);
        $staleCopy = PurchaseOrder::query()->findOrFail($order->id);

        $this->update($order, ['sales_order_id' => $first->id]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('set once');

        $this->update($staleCopy, ['sales_order_id' => $second->id]);
    }

    public function test_the_lines_of_a_sale_cannot_be_replaced_while_an_order_buys_for_one_of_them(): void
    {
        $sale = $this->saleWithStatus(SalesOrderStatusEnum::RECEIVED);
        $this->createFor($sale, [$this->line($sale->lines->first()->id)]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('buys for a line of this sales order');

        $this->replaceSaleLines($sale);
    }

    public function test_the_lines_of_a_sale_can_be_replaced_once_its_order_is_cancelled(): void
    {
        $sale = $this->saleWithStatus(SalesOrderStatusEnum::RECEIVED);
        $order = $this->createFor($sale, [$this->line($sale->lines->first()->id)]);
        PurchaseOrder::query()->whereKey($order->id)->update(['document_status' => PurchaseOrderStatusEnum::CANCELLED->value]);

        $this->assertCount(1, $this->replaceSaleLines($sale)->lines);
    }

    public function test_a_sale_cancelled_after_the_order_was_prepared_is_refused_on_create(): void
    {
        $sale = $this->saleWithLines();
        $data = PurchaseOrderData::fromMultiple(
            $this->kanvasApp,
            static::$cachedUser,
            $this->company,
            [
                'vendor_id' => $this->seedTestOrganization('Race Vendor')->getId(),
                'sales_order_id' => $sale->id,
                'currency' => 'USD',
                'lines' => [$this->line(null)],
            ]
        );
        new CancelSalesOrderAction($sale, 'Customer withdrew')->execute();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cancelled');

        new CreatePurchaseOrderAction($data)->execute();
    }

    public function test_a_sale_cancelled_after_the_edit_was_prepared_is_refused_on_attach(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor(null, [$this->line(null)]);
        $data = PurchaseOrderData::forUpdate(
            $order,
            $this->kanvasApp,
            static::$cachedUser,
            $this->company,
            ['sales_order_id' => $sale->id]
        );
        new CancelSalesOrderAction($sale, 'Customer withdrew')->execute();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cancelled');

        new UpdatePurchaseOrderAction($order, $data)->execute();
    }

    public function test_a_notes_edit_that_repeats_the_same_closed_sale_still_saves(): void
    {
        $sale = $this->saleWithLines();
        $order = $this->createFor($sale, [$this->line(null)]);
        $this->saleWithStatus(SalesOrderStatusEnum::CANCELLED, $sale);

        $edited = $this->update($order, ['sales_order_id' => $sale->id, 'notes' => 'Vendor called']);

        $this->assertSame('Vendor called', $edited->notes);
    }

    public function test_a_sale_line_removed_after_the_order_was_prepared_is_refused_on_create(): void
    {
        $sale = $this->saleWithLines();
        $lineId = $sale->lines->first()->id;
        $data = PurchaseOrderData::fromMultiple(
            $this->kanvasApp,
            static::$cachedUser,
            $this->company,
            [
                'vendor_id' => $this->seedTestOrganization('Race Vendor Two')->getId(),
                'sales_order_id' => $sale->id,
                'currency' => 'USD',
                'lines' => [$this->line($lineId)],
            ]
        );
        SalesOrderLine::query()->whereKey($lineId)->delete();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not on the sales order');

        new CreatePurchaseOrderAction($data)->execute();
    }

    private function replaceSaleLines(SalesOrder $sale): SalesOrder
    {
        return new UpdateSalesOrderAction(
            $sale,
            SalesOrderData::forUpdate(
                $sale,
                $this->kanvasApp,
                static::$cachedUser,
                $this->company,
                ['lines' => [['description' => 'Pallet of rice', 'quantity' => 1, 'unit_price' => 20]]]
            )
        )->execute();
    }

    private function saleWithStatus(SalesOrderStatusEnum $status, ?SalesOrder $sale = null): SalesOrder
    {
        $sale ??= $this->saleWithLines();
        SalesOrder::query()->whereKey($sale->id)->update(['document_status' => $status->value]);

        return $sale->fresh();
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function update(PurchaseOrder $order, array $changes): PurchaseOrder
    {
        return new UpdatePurchaseOrderAction(
            $order,
            PurchaseOrderData::forUpdate(
                $order,
                $this->kanvasApp,
                static::$cachedUser,
                $this->company,
                $changes
            ),
        )->execute();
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
