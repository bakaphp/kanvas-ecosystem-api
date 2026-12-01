<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Actions;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\FxRates\Services\FxRateService;
use Kanvas\Scribe\Ledger\Actions\PostJournalEntryAction;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Services\AccountResolverService;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditJournalEntryComposerService;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;

/**
 * Money a customer pays before there is an invoice for it. It is banked and owed back to the customer
 * (Customer Prepayments) until `ApplyCustomerCreditAction` puts it on an invoice or it is refunded.
 */
class RecordCustomerPrepaymentAction
{
    public function __construct(
        public readonly Organization $customer,
        public readonly float $amountNative,
        public readonly string $currency,
        public readonly PaymentMethodEnum $method = PaymentMethodEnum::MANUAL,
        public readonly ?int $bankAccountId = null,
        public readonly ?string $reference = null,
        public readonly ?Carbon $paidAt = null,
        public readonly ?UserInterface $user = null,
        public readonly AccountSubTypeEnum $cashAccountSubType = AccountSubTypeEnum::CASH_CHECKING,
        public readonly ?float $fxRateToBase = null,
        protected readonly CustomerCreditJournalEntryComposerService $composer
            = new CustomerCreditJournalEntryComposerService(),
        protected readonly AccountResolverService $accounts = new AccountResolverService(),
        protected readonly FxRateService $fxRates = new FxRateService(),
    ) {
    }

    public function execute(): Payment
    {
        if ($this->amountNative <= 0) {
            throw new ValidationException("A prepayment must be positive (got {$this->amountNative}).");
        }

        return DB::connection('accounting')->transaction(function (): Payment {
            $payment = new CreateScribePaymentAction(
                app: $this->customer->app,
                company: $this->customer->company,
                amountNative: $this->amountNative,
                currency: strtoupper($this->currency),
                direction: PaymentDirectionEnum::INBOUND,
                method: $this->method,
                user: $this->user,
                fxRateToBase: $this->rate(),
                paymentDate: $this->paidAt ?? Carbon::today(),
                bankAccountId: $this->bankAccountId,
                reference: $this->reference,
                notes: "Prepayment from {$this->customer->name}",
                metadata: [
                    CustomerCreditService::METADATA_KEY => CustomerCreditService::marker(
                        (int) $this->customer->getId(),
                        AccountSubTypeEnum::CUSTOMER_PREPAYMENTS
                    ),
                ],
            )->execute();

            new PostJournalEntryAction(
                data: $this->composer->composePrepayment($payment, $this->cashAccountSubType),
                postedByUser: $this->user,
            )->execute();

            return $payment;
        });
    }

    /**
     * No invoice carries a rate for this money, so one in another currency than the ledger needs the rate given
     * or the published one: nothing is booked at an assumed rate.
     */
    private function rate(): float
    {
        $ledgerCurrency = $this->accounts->ledgerCurrency($this->customer->app, $this->customer->company);

        if ($ledgerCurrency === null || strtoupper($this->currency) === $ledgerCurrency) {
            return 1.0;
        }

        $rate = $this->fxRateToBase ?? $this->fxRates->conversionRate(
            $this->customer->app,
            $this->currency,
            $ledgerCurrency,
            $this->paidAt ?? Carbon::today()
        );

        if ($rate === null) {
            throw new ValidationException(
                "There is no exchange rate from {$this->currency} to {$ledgerCurrency} for that day. Give the rate."
            );
        }

        return $rate;
    }
}
