<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Delivery\Services\DocumentPdfMailerService;
use Kanvas\Scribe\SalesOrders\Enums\SalesOrderStatusEnum;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoStockNoticeNotification;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoStockNotice;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Users\Models\Users;
use Throwable;

/** Tells the customer what is available, never changing the order; a plain email, as there is no page for it. */
class SendCustomerPoStockNoticeAction
{
    public const string SENT_FIELD = 'customer_po_stock_notice';

    /**
     * @param list<string> $recipients
     */
    public function __construct(
        private readonly SalesOrder $order,
        private readonly Users $user,
        private readonly array $recipients,
        private readonly ?string $note = null,
    ) {
    }

    /**
     * One mail per address, so one that fails does not hide who already has the notice.
     *
     * @return array{sent_to: list<string>, failed: list<string>}
     */
    public function execute(): array
    {
        if (! $this->order->reviewedByIntake() || $this->order->document_status !== SalesOrderStatusEnum::RECEIVED) {
            throw new ValidationException(
                "{$this->order->order_number} is not a customer PO waiting for review, so no stock notice is sent."
            );
        }

        $notice = new CustomerPoStockNotice()->of($this->order);

        if (! $notice['short']) {
            throw new ValidationException("No line of {$this->order->order_number} is short of stock.");
        }

        $recipients = DocumentPdfMailerService::validRecipients($this->recipients, 'stock notice');

        $sentTo = [];
        $failed = [];

        foreach ($recipients as $email) {
            try {
                NotificationFacade::route('mail', $email)
                    ->notifyNow(new CustomerPoStockNoticeNotification($this->order, $notice, $this->note));
                $sentTo[] = $email;
            } catch (Throwable $e) {
                report($e);
                $failed[] = $email;
            }
        }

        if ($sentTo !== []) {
            $this->order->set(self::SENT_FIELD, [
                'sent_at' => Carbon::now()->toIso8601String(),
                'sent_to' => $sentTo,
                'users_id' => $this->user->getId(),
            ]);
        }

        return ['sent_to' => $sentTo, 'failed' => $failed];
    }
}
