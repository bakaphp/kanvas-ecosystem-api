<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Payments\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Invoices\Enums\AllocationSourceTypeEnum;
use Kanvas\Scribe\Invoices\Enums\AllocationStatusEnum;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;

/**
 * Money a customer has with the company that no invoice has taken yet: what a payment brought beyond the
 * invoice it paid, or a payment made before there was an invoice. The payment row is the credit; its metadata
 * names the customer and the liability account the money was booked to.
 */
class CustomerCreditService
{
    public const string METADATA_KEY = 'customer_credit';

    /** On a refund, the payment whose credit it was paid out of. */
    public const string REFUND_OF_KEY = 'refund_of_payment_id';

    /**
     * @return array{organization_id: int, account_sub_type: string, refunded_native: float}
     */
    public static function marker(int $organizationId, AccountSubTypeEnum $account): array
    {
        return [
            'organization_id' => $organizationId,
            'account_sub_type' => $account->value,
            'refunded_native' => 0.0,
        ];
    }

    public function moveToOrganization(Organization $from, Organization $to): int
    {
        $path = 'metadata->' . self::METADATA_KEY . '->organization_id';

        return Payment::query()
            ->fromApp($from->app)
            ->fromCompany($from->companies_id)
            ->where($path, $from->getId())
            ->update([$path => $to->getId()]);
    }

    public function isCredit(Payment $payment): bool
    {
        return isset($payment->metadata[self::METADATA_KEY]['organization_id']);
    }

    public function organizationId(Payment $payment): ?int
    {
        return $this->isCredit($payment) ? (int) $payment->metadata[self::METADATA_KEY]['organization_id'] : null;
    }

    public function account(Payment $payment): AccountSubTypeEnum
    {
        return AccountSubTypeEnum::from((string) $payment->metadata[self::METADATA_KEY]['account_sub_type']);
    }

    /**
     * The kind of credit, as the allocation it becomes on the invoice it pays.
     */
    public function sourceType(Payment $payment): AllocationSourceTypeEnum
    {
        return $this->account($payment) === AccountSubTypeEnum::CUSTOMER_PREPAYMENTS
            ? AllocationSourceTypeEnum::PREPAYMENT
            : AllocationSourceTypeEnum::OVERPAYMENT;
    }

    public function refundedNative(Payment $payment): float
    {
        return (float) ($payment->metadata[self::METADATA_KEY]['refunded_native'] ?? 0.0);
    }

    /**
     * What is left of the credit, in the payment's currency. A credit only pays invoices of its own currency, so
     * the native amounts add up. A payment that was reversed or never cleared holds no money, whatever it has
     * allocated.
     */
    public function availableNative(Payment $payment): float
    {
        if (! $this->isCredit($payment) || $payment->status !== PaymentStatusEnum::CLEARED) {
            return 0.0;
        }

        $allocated = InvoicePaymentAllocation::query()
            ->where('payment_id', $payment->getId())
            ->where('status', AllocationStatusEnum::ACTIVE->value)
            ->whereNotIn('source_type', AllocationSourceTypeEnum::nonCashValues())
            ->sum('amount_native');

        $left = Money::of((float) $payment->amount_native)
            ->minus(Money::of((float) $allocated))
            ->minus(Money::of($this->refundedNative($payment)));

        return $left->isPositive() ? Money::stored($left) : 0.0;
    }

    /**
     * The payments on which a customer still has money, oldest first.
     *
     * @return Collection<int, Payment>
     */
    public function forCustomer(AppInterface $app, CompanyInterface $company, int $organizationId): Collection
    {
        return Payment::query()
            ->fromApp($app)
            // An explicit id prevents an app key from widening this customer's company scope.
            ->fromCompany($company->getId())
            ->notDeleted()
            ->where('direction', PaymentDirectionEnum::INBOUND->value)
            ->where('status', PaymentStatusEnum::CLEARED->value)
            ->where('metadata->' . self::METADATA_KEY . '->organization_id', $organizationId)
            ->orderBy('id')
            ->get()
            ->filter(fn (Payment $payment): bool => $this->availableNative($payment) > 0)
            ->values();
    }

    /**
     * A payment's metadata can arrive from a caller (the GraphQL input, a connector). These two keys decide who
     * holds credit and which credit a reversed refund gives back, so only the actions that book them write them.
     *
     * @param array<string, mixed>|null $metadata
     *
     * @return array<string, mixed>|null
     */
    public static function withoutReservedKeys(?array $metadata): ?array
    {
        return $metadata === null
            ? null
            : array_diff_key($metadata, [self::METADATA_KEY => true, self::REFUND_OF_KEY => true]);
    }

    public function recordRefund(Payment $credit, float $amountNative): void
    {
        $this->setRefunded($credit, Money::of($this->refundedNative($credit))->plus(Money::of($amountNative)));
    }

    /**
     * A refund that was taken back: the customer has that money with the company again.
     */
    public function restoreRefund(Payment $credit, float $amountNative): void
    {
        $refunded = Money::of($this->refundedNative($credit))->minus(Money::of($amountNative));

        $this->setRefunded($credit, $refunded->isNegative() ? Money::of(0) : $refunded);
    }

    private function setRefunded(Payment $credit, BigDecimal $refunded): void
    {
        $metadata = $credit->metadata;
        $metadata[self::METADATA_KEY]['refunded_native'] = Money::stored($refunded);
        $credit->metadata = $metadata;
        $credit->saveOrFail();
    }
}
