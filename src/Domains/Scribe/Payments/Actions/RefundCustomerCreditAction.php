<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Actions;

use Baka\Support\Money;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Ledger\Actions\Concerns\LocksDocumentRow;
use Kanvas\Scribe\Ledger\Actions\PostJournalEntryAction;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditJournalEntryComposerService;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;

/**
 * Gives a customer back money they have with the company. The refund is its own outbound payment; the credit
 * it draws on remembers how much of it has been returned, so it cannot also pay an invoice.
 */
class RefundCustomerCreditAction
{
    use LocksDocumentRow;

    public function __construct(
        public readonly Payment $credit,
        public readonly float $amountNative,
        public readonly PaymentMethodEnum $method = PaymentMethodEnum::MANUAL,
        public readonly ?int $bankAccountId = null,
        public readonly ?string $reference = null,
        public readonly ?Carbon $paidAt = null,
        public readonly ?UserInterface $user = null,
        public readonly AccountSubTypeEnum $cashAccountSubType = AccountSubTypeEnum::CASH_CHECKING,
        protected readonly CustomerCreditJournalEntryComposerService $composer
            = new CustomerCreditJournalEntryComposerService(),
        protected readonly CustomerCreditService $credits = new CustomerCreditService(),
    ) {
    }

    public function execute(): Payment
    {
        return $this->withRowLocked($this->credit, function (): Payment {
            $credit = $this->credit;

            if (! $this->credits->isCredit($credit) || $credit->status !== PaymentStatusEnum::CLEARED) {
                throw new ValidationException("Payment {$credit->getId()} holds no customer credit to refund.");
            }

            if ($this->amountNative <= 0) {
                throw new ValidationException("A refund must be positive (got {$this->amountNative}).");
            }

            $available = $this->credits->availableNative($credit);

            if (Money::of($this->amountNative)->isGreaterThan(Money::of($available)->plus('0.0001'))) {
                throw new ValidationException(
                    'The customer has ' . Money::format($available) . " {$credit->currency} left on payment "
                    . "{$credit->getId()}: {$this->amountNative} cannot be refunded."
                );
            }

            $refund = new CreateScribePaymentAction(
                app: $credit->app,
                company: $credit->company,
                amountNative: $this->amountNative,
                currency: (string) $credit->currency,
                direction: PaymentDirectionEnum::OUTBOUND,
                method: $this->method,
                user: $this->user,
                fxRateToBase: (float) $credit->fx_rate_to_base,
                paymentDate: $this->paidAt ?? Carbon::today(),
                bankAccountId: $this->bankAccountId,
                reference: $this->reference,
                notes: "Refund of customer credit (payment {$credit->getId()})",
                metadata: [CustomerCreditService::REFUND_OF_KEY => $credit->getId()],
            )->execute();

            new PostJournalEntryAction(
                data: $this->composer->composeRefund($refund, $credit, $this->cashAccountSubType),
                postedByUser: $this->user,
            )->execute();

            $this->credits->recordRefund($credit, $this->amountNative);

            return $refund;
        });
    }
}
