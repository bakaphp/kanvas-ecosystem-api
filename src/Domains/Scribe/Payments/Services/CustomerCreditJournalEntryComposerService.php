<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Services;

use Kanvas\Scribe\Ledger\DataTransferObject\JournalEntry as JournalEntryData;
use Kanvas\Scribe\Ledger\DataTransferObject\JournalEntryLine as JournalEntryLineData;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Ledger\Services\AccountResolverService;
use Kanvas\Scribe\Payments\Models\Payment;
use Spatie\LaravelData\DataCollection;

/**
 * Entries for money that moves between the bank and what the company owes a customer, with no invoice involved:
 * a prepayment coming in, a refund going out.
 */
class CustomerCreditJournalEntryComposerService
{
    public function __construct(
        protected readonly AccountResolverService $accountResolver = new AccountResolverService(),
        protected readonly CustomerCreditService $credits = new CustomerCreditService(),
    ) {
    }

    /**
     * DR Cash / CR the customer's credit account.
     */
    public function composePrepayment(Payment $payment, AccountSubTypeEnum $cashAccountSubType): JournalEntryData
    {
        return $this->compose(
            payment: $payment,
            credit: $payment,
            cashAccountSubType: $cashAccountSubType,
            moneyIn: true,
            memo: 'Customer prepayment received',
        );
    }

    /**
     * DR the customer's credit account / CR Cash, at the rate the credit was booked at.
     */
    public function composeRefund(
        Payment $refund,
        Payment $credit,
        AccountSubTypeEnum $cashAccountSubType
    ): JournalEntryData {
        return $this->compose(
            payment: $refund,
            credit: $credit,
            cashAccountSubType: $cashAccountSubType,
            moneyIn: false,
            memo: "Customer credit refunded (payment {$credit->getId()})",
        );
    }

    private function compose(
        Payment $payment,
        Payment $credit,
        AccountSubTypeEnum $cashAccountSubType,
        bool $moneyIn,
        string $memo
    ): JournalEntryData {
        $app = $payment->app;
        $company = $payment->company;

        $cashAccount = $payment->bankAccount?->glAccount
            ?? $this->accountResolver->bySubType($app, $company, $cashAccountSubType);
        $creditAccount = $this->accountResolver->bySubType($app, $company, $this->credits->account($credit));

        return new JournalEntryData(
            app: $app,
            company: $company,
            postedAt: $payment->payment_date,
            sourceType: 'payment',
            lines: new DataCollection(JournalEntryLineData::class, [
                $this->line(
                    payment: $payment,
                    accountId: (int) $cashAccount->id,
                    debit: $moneyIn,
                    sortOrder: 0,
                    memo: $memo,
                ),
                $this->line(
                    payment: $payment,
                    accountId: (int) $creditAccount->id,
                    debit: ! $moneyIn,
                    sortOrder: 1,
                    memo: $memo,
                    customerId: $this->credits->organizationId($credit),
                ),
            ]),
            sourceId: $payment->getId(),
            memo: $memo,
            source: $payment->source,
            externalId: $payment->external_id,
            origin: JournalEntryOriginEnum::KANVAS,
        );
    }

    private function line(
        Payment $payment,
        int $accountId,
        bool $debit,
        int $sortOrder,
        string $memo,
        ?int $customerId = null
    ): JournalEntryLineData {
        $amountNative = (float) $payment->amount_native;
        $amountBase = (float) $payment->amount_base;

        return new JournalEntryLineData(
            account_id: $accountId,
            debit_native: $debit ? $amountNative : 0.0,
            credit_native: $debit ? 0.0 : $amountNative,
            debit_base: $debit ? $amountBase : 0.0,
            credit_base: $debit ? 0.0 : $amountBase,
            currency: $payment->currency,
            fx_rate_to_base: (float) $payment->fx_rate_to_base,
            sort_order: $sortOrder,
            customer_billable_type: $customerId === null ? null : 'organization',
            customer_billable_id: $customerId,
            memo: $memo,
        );
    }
}
