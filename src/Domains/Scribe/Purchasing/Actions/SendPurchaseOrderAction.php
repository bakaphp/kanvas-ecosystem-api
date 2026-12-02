<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Purchasing\Actions;

use Closure;
use Illuminate\Support\Carbon;
use Kanvas\Scribe\Delivery\Services\DocumentPdfMailerService;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Purchasing\Enums\PurchaseOrderStatusEnum;
use Kanvas\Scribe\Purchasing\Exceptions\InvalidPurchaseOrderTransitionException;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Scribe\Purchasing\Services\PurchaseOrderPdfService;
use Kanvas\Scribe\Purchasing\Services\PurchaseOrderStateMachineService;
use Kanvas\Users\Models\Users;

/**
 * Emails an approved purchase order to the vendor as a PDF and marks it SENT. The email goes first: if it cannot be
 * sent the order stays approved. A sent order can be sent again, for instance to another contact.
 */
class SendPurchaseOrderAction
{
    use LocksDocumentRow;

    /**
     * @param list<string> $recipients
     * @param (Closure(string): string)|null $fetchPdf reads a stored file's bytes; the default fetches its URL
     */
    public function __construct(
        protected readonly PurchaseOrder $order,
        protected readonly Users $user,
        protected readonly array $recipients,
        protected readonly ?string $message = null,
        protected readonly ?Closure $fetchPdf = null,
        protected readonly PurchaseOrderStateMachineService $stateMachine = new PurchaseOrderStateMachineService(),
    ) {
    }

    public function execute(): PurchaseOrder
    {
        $recipients = DocumentPdfMailerService::validRecipients($this->recipients, 'purchase order');

        // The lock is held while the email goes out: an order cancelled or sent back to draft meanwhile must
        // neither reach the vendor nor be marked sent over its new state.
        return $this->withRowLocked($this->order, function () use ($recipients): PurchaseOrder {
            if (! $this->order->isIssuedByCompany()) {
                throw InvalidPurchaseOrderTransitionException::notIssuedByCompany($this->order, 'sent');
            }

            if ($this->order->document_status !== PurchaseOrderStatusEnum::SENT) {
                $this->stateMachine->assertTransition($this->order, PurchaseOrderStatusEnum::SENT);
            }

            $company = (string) $this->order->company->name;

            new DocumentPdfMailerService($this->order->app, $this->order->company, $this->fetchPdf)->send(
                recipients: $recipients,
                subject: "Purchase order {$this->order->order_number} from {$company}",
                intro: "Please find attached purchase order {$this->order->order_number} from {$company}.",
                pdf: new PurchaseOrderPdfService($this->order)->generate($this->user),
                note: $this->message,
            );

            $this->order->document_status = PurchaseOrderStatusEnum::SENT;
            $this->order->sent_at = Carbon::now();
            $this->order->sent_to = implode(', ', $recipients);
            $this->order->saveOrFail();

            return $this->order;
        });
    }
}
