<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Stripe\Actions;

use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\Connectors\Stripe\Enums\CustomFieldEnum;
use Kanvas\Connectors\Stripe\Support\StripeAccount;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Taxes\Models\OrderTaxSnapshot;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * Files a paid Stripe invoice's PDF as the receipt on the record its payment link was built for: a lead's
 * deposit, else an order, else a Scribe invoice. The link copies its own metadata onto the invoice
 * (StripePaymentLinkService::createPaymentLink), and that metadata is the only way back to the record.
 */
class AttachStripeInvoiceReceiptAction
{
    public const string FIELD_NAME = 'stripe_receipt';

    protected bool $sharedAccount;

    public function __construct(
        protected ReceiverWebhook $receiver,
        protected array $stripeInvoice,
    ) {
        $this->sharedAccount = StripeAccount::servesWholeApp($receiver);
    }

    public function execute(): array
    {
        $pdfUrl = (string) ($this->stripeInvoice['invoice_pdf'] ?? '');

        if ($pdfUrl === '') {
            return $this->result('Stripe invoice ' . $this->invoiceId() . ' has no PDF');
        }

        if (! $this->isStripeHosted($pdfUrl)) {
            return $this->result('Stripe invoice ' . $this->invoiceId() . ' PDF is not hosted by Stripe');
        }

        $metadata = $this->stripeInvoice['metadata'] ?? [];

        return match (true) {
            ! empty($metadata['leads_id']) && ! empty($metadata['message_id']) => $this->attachToDeposit(
                (int) $metadata['leads_id'],
                (int) $metadata['message_id'],
                $pdfUrl
            ),
            ! empty($metadata['order_id']) => $this->attachToRecord(
                $this->scoped(Order::query())->where('id', (int) $metadata['order_id'])->first(),
                $pdfUrl
            ),
            ! empty($metadata['snapshot_uuid']) => $this->attachToSnapshotOrder(
                (string) $metadata['snapshot_uuid'],
                $pdfUrl
            ),
            ! empty($metadata['invoice_id']) => $this->attachToRecord(
                $this->scoped(Invoice::query())->where('id', (int) $metadata['invoice_id'])->first(),
                $pdfUrl
            ),
            default => $this->result('Stripe invoice ' . $this->invoiceId() . ' is not linked to a Kanvas record'),
        };
    }

    protected function attachToDeposit(int $leadId, int $messageId, string $pdfUrl): array
    {
        /** @var Lead|null $lead */
        $lead = $this->scoped(Lead::query())->where('id', $leadId)->first();

        if ($lead === null) {
            return $this->result('No lead ' . $leadId . ' for this receiver');
        }

        $sentEngagement = Engagement::query()
            ->fromApp($lead->apps_id)
            ->fromCompany($lead->companies_id)
            ->where('leads_id', $lead->getId())
            ->where('message_id', $messageId)
            ->first();

        if ($sentEngagement === null) {
            return $this->result('No deposit engagement for message ' . $messageId . ' on lead ' . $leadId);
        }

        $sentMessage = $sentEngagement->message;

        return SubmitStripeDepositAction::lock(
            $sentMessage,
            function () use ($sentEngagement, $sentMessage, $lead, $pdfUrl): array {
                if ($this->alreadyFiled($sentMessage)) {
                    return $this->result('Receipt ' . $this->invoiceId() . ' already filed');
                }

                $receipt = $this->storeReceipt($pdfUrl, $lead->company);
                $submitted = new SubmitStripeDepositAction($sentEngagement, $sentMessage)
                    ->execute($this->stripeInvoice, [$receipt]);
                $this->markFiled($sentMessage);

                return $this->result('Receipt filed on deposit engagement ' . $submitted->getId(), $receipt->getId());
            }
        );
    }

    /**
     * A tax-engine checkout only becomes an order once payment_intent.succeeded completes it, which can land
     * after this event. A non-2xx makes Stripe redeliver it later.
     */
    protected function attachToSnapshotOrder(string $snapshotUuid, string $pdfUrl): array
    {
        $snapshot = OrderTaxSnapshot::query()
            ->fromApp($this->receiver->apps_id)
            ->where('uuid', $snapshotUuid)
            ->first();

        if ($snapshot === null) {
            return $this->result('No checkout snapshot ' . $snapshotUuid);
        }

        if ($snapshot->order_id === null) {
            return [...$this->result('Checkout ' . $snapshotUuid . ' has no order yet'), 'status' => 409];
        }

        return $this->attachToRecord(
            $this->scoped(Order::query())->where('id', $snapshot->order_id)->first(),
            $pdfUrl
        );
    }

    protected function attachToRecord(?Model $record, string $pdfUrl): array
    {
        if ($record === null) {
            return $this->result('No Kanvas record for this receiver for Stripe invoice ' . $this->invoiceId());
        }

        return Cache::lock('stripe-receipt:' . $this->invoiceId(), SubmitStripeDepositAction::LOCK_SECONDS)->block(
            15,
            function () use ($record, $pdfUrl): array {
                if ($this->alreadyFiled($record)) {
                    return $this->result('Receipt ' . $this->invoiceId() . ' already filed');
                }

                $receipt = $this->storeReceipt($pdfUrl, $record->company);
                $record->addFile($receipt, self::FIELD_NAME);
                $this->markFiled($record);

                return $this->result(
                    'Receipt filed on ' . class_basename($record) . ' ' . $record->getKey(),
                    $receipt->getId()
                );
            }
        );
    }

    /**
     * A receiver on the app-level key serves every company on it, so only the app bounds the lookup;
     * a company's own Stripe account only ever pays for that company's records.
     */
    protected function scoped(Builder $query): Builder
    {
        return $query
            ->fromApp($this->receiver->apps_id)
            ->when(
                ! $this->sharedAccount,
                fn (Builder $query) => $query->fromCompany($this->receiver->companies_id)
            )
            ->notDeleted();
    }

    /**
     * The file is stored as the customer's receipt, so only Stripe's own copy is fetched.
     */
    protected function isStripeHosted(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && ($host === 'stripe.com' || str_ends_with($host, '.stripe.com'));
    }

    protected function storeReceipt(string $pdfUrl, CompanyInterface $company): Filesystem
    {
        return new FilesystemServices($this->receiver->app, $company)->uploadFileFromUrl(
            $pdfUrl,
            $this->receiver->user,
            'stripe-receipt-' . ($this->stripeInvoice['number'] ?? $this->invoiceId()) . '.pdf'
        );
    }

    protected function alreadyFiled(Model $record): bool
    {
        return in_array($this->invoiceId(), $this->filedInvoiceIds($record), true);
    }

    protected function markFiled(Model $record): void
    {
        $record->set(
            CustomFieldEnum::STRIPE_RECEIPT_INVOICE_IDS->value,
            [...$this->filedInvoiceIds($record), $this->invoiceId()]
        );
    }

    /**
     * @return array<string>
     */
    protected function filedInvoiceIds(Model $record): array
    {
        return (array) ($record->get(CustomFieldEnum::STRIPE_RECEIPT_INVOICE_IDS->value) ?? []);
    }

    protected function invoiceId(): string
    {
        return (string) ($this->stripeInvoice['id'] ?? '');
    }

    protected function result(string $message, ?int $filesystemId = null): array
    {
        return [
            'message' => $message,
            'response' => $filesystemId,
        ];
    }
}
