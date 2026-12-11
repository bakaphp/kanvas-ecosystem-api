<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\Money;
use Brick\Math\BigDecimal;
use Kanvas\Connectors\SalesAssist\LinkedFields\LinkedFieldsSource;

/**
 * The deal's amounts as typed in the prefill, and the totals worked out from them.
 */
class DealFields extends FieldSection
{
    /**
     * Fixed amounts the legacy form added to the selling price and to the total due; the reason for
     * them was never written down.
     */
    private const array SELLING_PRICE_FIXED_FEES = ['5', '1.5'];
    private const string TOTAL_DUE_FIXED_FEE = '2';

    /**
     * Shown as "0.00" when the prefill leaves them empty.
     */
    private const array AMOUNTS = [
        'prefill.base-monthly-payment',
        'prefill.total-monthly-payment',
        'prefill.down-payment',
        'prefill.security-deposit',
        'prefill.first-payment',
        'prefill.taxes',
        'prefill.acquisition-fee',
        'prefill.sale-type',
        'prefill.selling-price',
        'prefill.temp-tag-fee',
        'prefill.estimated-tag-title',
        'prefill.deposit',
    ];

    public function __construct(
        LinkedFieldsSource $source,
        private readonly mixed $tradeInPayOff,
    ) {
        parent::__construct($source);
    }

    public function fields(): array
    {
        $prefill = fn (string $key): BigDecimal => $this->amount($this->source->prefillValue($key));
        $sellingPrice = $prefill('prefill.selling-price');

        $totalSellingPrice = $sellingPrice->isGreaterThanOrEqualTo(1)
            ? Money::sum($sellingPrice, ...self::SELLING_PRICE_FIXED_FEES)
            : BigDecimal::zero();

        $netAllowance = $this->source->prefillValue('lead.trade-in.value') !== null
            ? $prefill('lead.trade-in.value')->minus($this->amount($this->tradeInPayOff))
            : BigDecimal::zero();

        $totalDue = ! $totalSellingPrice->isZero() && ! $netAllowance->isZero()
            ? Money::sum(
                $totalSellingPrice->minus($netAllowance),
                $this->amount($this->source->conveyanceFee()),
                $prefill('prefill.sales-tax'),
                $prefill('prefill.estimated-tag-title'),
                $prefill('prefill.temp-tag-fee'),
                self::TOTAL_DUE_FIXED_FEE
            )
            : BigDecimal::zero();

        $balanceFinanced = ! $totalDue->isZero() && $this->source->prefillValue('prefill.deposit') !== null
            ? $totalDue->minus(Money::sum(
                $prefill('prefill.deposit'),
                $prefill('prefill.rebate'),
                $prefill('prefill.down-payment')
            ))
            : BigDecimal::zero();

        $total = ! $totalDue->isZero()
            ? Money::sum($totalDue, $netAllowance, $this->amount($this->source->pdf('prefill.rebate')))
            : BigDecimal::zero();

        $fields = [
            'prefill.sales-tax' => $this->filledOrNull($this->source->prefillValue('prefill.sales-tax')),
            'prefill.loan_date' => $this->filledOrNull($this->source->prefillValue('prefill.loan_date')),
            'prefill.rebate' => $this->source->prefillValue('prefill.rebate') ?? '0.00',
            'prefill.total-selling-price' => Money::plain($totalSellingPrice),
            'prefill.total-due' => Money::plain($totalDue),
            'prefill.balance-financed' => Money::plain($balanceFinanced),
            'prefill.total' => Money::plain($total),
        ];

        foreach (self::AMOUNTS as $key) {
            $fields[$key] = $this->filledOrNull($this->source->prefillValue($key)) ?? '0.00';
        }

        return $fields;
    }
}
