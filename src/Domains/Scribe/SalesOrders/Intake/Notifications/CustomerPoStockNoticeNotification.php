<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Notifications;

use Baka\Support\Str;
use Illuminate\Support\Facades\View;
use Kanvas\Notifications\Notification;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Override;

/**
 * Tells a customer what of their PO is available, with the order as it could ship today.
 */
class CustomerPoStockNoticeNotification extends Notification
{
    private const string VIEW = 'emails.scribe.customer-po-stock-notice';

    public array $channels = ['mail'];

    /**
     * @param array<string, mixed> $notice CustomerPoStockNotice::of()
     */
    public function __construct(SalesOrder $order, array $notice, ?string $note = null)
    {
        parent::__construct($order->company, [
            'app' => $order->app,
            'company' => $order->company,
        ]);

        $po = $order->carriesOurPoNumber() ? $order->order_number : $order->customer_po_number;

        $this->setSubject("Availability for your PO {$po}");
        $this->setData([
            'company_name' => $order->company->name,
            'customer_name' => $order->customer?->name,
            'po' => $po,
            'notice' => $notice,
            'note' => Str::trimToNull($note),
        ]);
    }

    #[Override]
    public function getEmailContent(): string
    {
        return View::make(self::VIEW, $this->getData())->render();
    }
}
