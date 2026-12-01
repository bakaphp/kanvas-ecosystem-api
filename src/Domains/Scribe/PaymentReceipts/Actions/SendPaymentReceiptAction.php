<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PaymentReceipts\Actions;

use Baka\Support\Str;
use Closure;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Scribe\Delivery\Services\BillingContactResolverService;
use Kanvas\Scribe\Delivery\Services\DocumentPdfMailerService;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use Kanvas\Scribe\PaymentReceipts\Services\PaymentReceiptPdfService;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Users\Models\Users;

/**
 * Emails a payment receipt to the customer as a PDF and records who it went to. With no address given it goes
 * to the customer's billing contacts. A receipt can be sent again, for instance to another contact.
 *
 * A plain email for now: receipts have no engagement page yet, so this is the one customer document that does
 * not travel as a tracked engagement.
 */
class SendPaymentReceiptAction
{
    /** `payment_receipts.sent_to` is 500 characters; the ledger event keeps every address. */
    private const int SENT_TO_LENGTH = 500;

    /**
     * @param array<int, string> $recipients
     * @param (Closure(string): string)|null $fetchPdf reads a stored file's bytes; the default fetches its URL
     */
    public function __construct(
        protected readonly PaymentReceipt $receipt,
        protected readonly Users $user,
        protected readonly array $recipients = [],
        protected readonly ?string $message = null,
        protected readonly ?Closure $fetchPdf = null,
    ) {
    }

    public function execute(): PaymentReceipt
    {
        $payment = $this->receipt->payment;

        if ($this->receipt->isVoided()) {
            throw new ValidationException(
                "Receipt {$this->receipt->receipt_number} is void, so it is not sent."
            );
        }

        if ($payment->status !== PaymentStatusEnum::CLEARED) {
            throw new ValidationException(
                "Receipt {$this->receipt->receipt_number} is for a payment that is {$payment->status->value}, "
                . 'so it is not sent.'
            );
        }

        $recipients = DocumentPdfMailerService::validRecipients(
            $this->recipients === [] ? $this->billingContactEmails() : $this->recipients,
            'payment receipt'
        );

        $company = (string) $this->receipt->company->name;

        new DocumentPdfMailerService($this->receipt->app, $this->receipt->company, $this->fetchPdf)->send(
            recipients: $recipients,
            subject: "Payment receipt {$this->receipt->receipt_number} from {$company}",
            intro: "Please find attached payment receipt {$this->receipt->receipt_number} from {$company}. "
                . 'Thank you for your payment.',
            pdf: new PaymentReceiptPdfService($this->receipt)->existingOrGenerate($this->user),
            note: $this->message,
        );

        $this->receipt->sent_at = Carbon::now();
        $this->receipt->sent_to = Str::limit(implode(', ', $recipients), self::SENT_TO_LENGTH - 3);
        $this->receipt->saveOrFail();

        $this->receipt->emitLedgerEvent(
            'accounting.payment_receipt.sent',
            payload: [
                'receipt_number' => $this->receipt->receipt_number,
                'payment_id' => $this->receipt->payment_id,
                'sent_to' => $recipients,
            ],
            actorType: 'User',
            actorId: $this->user->getId(),
        );

        return $this->receipt;
    }

    /**
     * @return list<string>
     */
    private function billingContactEmails(): array
    {
        $customer = $this->receipt->customer;
        $contacts = $customer === null ? [] : new BillingContactResolverService()->billingContactsOf($customer);

        $emails = [];

        foreach ($contacts as $person) {
            /** @var People $person */
            if (ConsentGuard::isPersonDoNotContact($person)) {
                continue;
            }

            $email = $person->contacts()
                ->whereIn('contacts_types_id', Contact::EMAIL_TYPES)
                ->deliverable()
                ->value('value');

            if ($email !== null) {
                $emails[] = (string) $email;
            }
        }

        if ($emails === []) {
            throw new ValidationException(
                "{$this->receipt->customer_name} has no billing contact with an email on file. "
                . 'Give the address to send the receipt to.'
            );
        }

        return $emails;
    }
}
