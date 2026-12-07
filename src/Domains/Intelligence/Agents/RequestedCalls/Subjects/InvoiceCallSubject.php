<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls\Subjects;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\RequestedCalls\Contracts\CallSubject;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Override;

/**
 * A call about an invoice the customer still owes: only an issued or sent invoice with a balance
 * due, made by the company's collections agent when it has one, to the customer organization's
 * people.
 */
final class InvoiceCallSubject implements CallSubject
{
    public const string TYPE = 'invoice';

    public function __construct(
        private readonly Invoice $invoice,
    ) {
    }

    #[Override]
    public function reference(): array
    {
        return ['type' => self::TYPE, 'id' => $this->invoice->getId()];
    }

    #[Override]
    public function refusal(): ?string
    {
        $number = $this->invoice->invoice_number;

        if ($this->invoice->document_type !== DocumentTypeEnum::INVOICE) {
            return "Document {$number} is not an invoice, so there is nothing to collect.";
        }
        if ($this->invoice->isPaid()) {
            return "Invoice {$number} is already paid.";
        }
        if (! in_array($this->invoice->document_status, [InvoiceDocumentStatusEnum::ISSUED, InvoiceDocumentStatusEnum::SENT], true)) {
            return "Invoice {$number} hasn't been issued to the customer, so it can't be collected yet.";
        }
        if ((float) $this->invoice->balance_due_native <= 0) {
            return "Invoice {$number} has no balance due.";
        }

        return null;
    }

    #[Override]
    public function facts(): array
    {
        $dueDate = $this->invoice->due_date;
        $daysOverdue = $dueDate !== null && $dueDate->isPast() ? (int) $dueDate->diffInDays(now()) : 0;

        return array_filter([
            'invoice_number' => (string) $this->invoice->invoice_number,
            'balance_due' => number_format((float) $this->invoice->balance_due_native, 2, '.', ''),
            'currency' => $this->invoice->getPayableCurrency(),
            'due_date' => $dueDate?->toDateString() ?? '',
            'days_overdue' => (string) $daysOverdue,
        ], fn (string $value): bool => $value !== '');
    }

    #[Override]
    public function defaultAgentSetting(): ConfigurationEnum
    {
        return ConfigurationEnum::VOICE_COLLECTIONS_AGENT_ID;
    }

    #[Override]
    public function people(): array
    {
        $customer = $this->invoice->customer;
        if ($customer === null) {
            return [];
        }

        return $customer->peoples()
            ->notDeleted()
            ->get()
            ->filter(fn (People $people): bool => $people->getAllPhones()->isNotEmpty())
            ->values()
            ->all();
    }
}
