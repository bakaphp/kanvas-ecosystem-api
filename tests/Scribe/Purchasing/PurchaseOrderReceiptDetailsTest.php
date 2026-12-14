<?php

declare(strict_types=1);

namespace Tests\Scribe\Purchasing;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Purchasing\Actions\ReceivePurchaseOrderAction;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderConfigurationEnum;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderStatusEnum;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrderReceipt;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\CreatesTestPurchaseOrder;

class PurchaseOrderReceiptDetailsTest extends ScribeTestCase
{
    use CreatesTestPurchaseOrder;

    public function test_the_receiver_is_kept_by_name_apart_from_the_user_who_recorded_it(): void
    {
        $receipt = $this->receive(
            $this->sentOrder(),
            [['line_number' => 1, 'quantity' => 4]],
            receivedBy: '  Port warehouse crew  '
        );

        $this->assertSame('Port warehouse crew', $receipt->received_by);
        $this->assertSame(static::$cachedUser->getId(), $receipt->users_id);
    }

    public function test_a_receipt_without_a_receiver_leaves_it_empty(): void
    {
        $receipt = $this->receive($this->sentOrder(), [['line_number' => 1, 'quantity' => 4]]);

        $this->assertNull($receipt->received_by);
    }

    public function test_each_line_keeps_what_was_open_and_how_far_the_receipt_is_from_it(): void
    {
        $order = $this->sentOrder();

        $first = $this->receive($order, [['line_number' => 1, 'quantity' => 4]]);
        $second = $this->receive($order->fresh(), [['line_number' => 1, 'quantity' => 6]]);

        $this->assertSame('10.000000', $first->lines->first()->expected_qty);
        $this->assertSame(-6.0, $first->lines->first()->difference_qty);
        $this->assertSame('6.000000', $second->lines->first()->expected_qty);
        $this->assertSame(0.0, $second->lines->first()->difference_qty);
    }

    public function test_more_than_was_open_shows_as_a_positive_difference_within_the_tolerance(): void
    {
        $setting = PurchaseOrderConfigurationEnum::OVER_RECEIPT_TOLERANCE_PERCENT->value;
        $original = $this->company->get($setting);
        $this->company->set($setting, 20);

        try {
            $receipt = $this->receive($this->sentOrder(), [['line_number' => 1, 'quantity' => 12]]);
        } finally {
            $original === null ? $this->company->del($setting) : $this->company->set($setting, $original);
        }

        $this->assertSame(2.0, $receipt->lines->first()->difference_qty);
    }

    public function test_a_line_that_predates_the_difference_has_none_to_report(): void
    {
        $receipt = $this->receive($this->sentOrder(), [['line_number' => 1, 'quantity' => 4]]);
        $line = $receipt->lines->first();
        $line->expected_qty = null;

        $this->assertNull($line->difference_qty);
    }

    public function test_a_line_keeps_its_damaged_quantity_and_note(): void
    {
        $receipt = $this->receive($this->sentOrder(), [
            ['line_number' => 1, 'quantity' => 10, 'damaged_quantity' => 3, 'notes' => '  Water damage on 3 pallets '],
        ]);

        $line = $receipt->lines->first();

        $this->assertSame('3.000000', $line->damaged_qty);
        $this->assertSame('Water damage on 3 pallets', $line->notes);
        $this->assertSame('10.000000', $line->quantity);
    }

    public function test_a_line_with_no_damage_reports_none(): void
    {
        $receipt = $this->receive($this->sentOrder(), [['line_number' => 1, 'quantity' => 4]]);

        $this->assertSame('0.000000', $receipt->lines->first()->damaged_qty);
        $this->assertNull($receipt->lines->first()->notes);
    }

    public function test_more_damaged_than_received_is_refused_and_nothing_is_saved(): void
    {
        $order = $this->sentOrder();

        try {
            $this->receive($order, [['line_number' => 1, 'quantity' => 4, 'damaged_quantity' => 5]]);
            $this->fail('A damaged quantity above what arrived was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('damaged quantity', $e->getMessage());
        }

        $this->assertSame(0, PurchaseOrderReceipt::query()->where('purchase_order_id', $order->getId())->count());
        $this->assertSame(PurchaseOrderStatusEnum::SENT, $order->fresh()->document_status);
    }

    public function test_a_negative_damaged_quantity_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('damaged quantity');

        $this->receive($this->sentOrder(), [['line_number' => 1, 'quantity' => 4, 'damaged_quantity' => -1]]);
    }

    private function sentOrder(): PurchaseOrder
    {
        $order = $this->createPurchaseOrderFor(
            $this->seedTestOrganization('Receipt Details Vendor'),
            [['description' => 'Pallet of paper', 'quantity' => 10, 'unit_cost' => 12.5]]
        );
        $order->document_status = PurchaseOrderStatusEnum::SENT;
        $order->save();

        return $order;
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function receive(PurchaseOrder $order, array $lines, ?string $receivedBy = null): PurchaseOrderReceipt
    {
        return new ReceivePurchaseOrderAction(
            order: $order,
            user: static::$cachedUser,
            receivedOn: Carbon::parse('2026-12-09'),
            lines: $lines,
            receivedBy: $receivedBy,
        )->execute();
    }
}
