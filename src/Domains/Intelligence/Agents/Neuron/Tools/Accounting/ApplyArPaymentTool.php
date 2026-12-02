<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Scribe\Invoices\Actions\AllocateInvoicePaymentAction;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Scribe\Payments\DataTransferObject\PaymentAdjustment;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentWithholdingTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentWriteOffReasonEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

/** Applies a cash receipt to an existing AR invoice in the Kanvas ledger. */
#[AgentTool(name: 'Apply AR Payment', category: 'accounting')]
class ApplyArPaymentTool extends AbstractApplyPaymentTool
{
    protected string $name = 'apply_ar_payment';

    protected ?string $description = 'Applies a cash receipt to an existing AR invoice (partial or full) in Kanvas. '
        . 'Only call when the user explicitly asks to record a real customer payment against an invoice — never on a '
        . 'whim. Pass the method the person named (wire, ach, check, cash, card); a wire recorded as a check is wrong '
        . 'in the bank reconciliation. `amount` is always the money that actually arrived. When the customer paid less '
        . 'because they withheld tax (retenciones: ITBIS, ISR), pass what they withheld in sales_tax_withheld / '
        . 'income_tax_withheld and the invoice closes on money plus withholdings; never invent a withholding the '
        . 'person did not state. When the money is short by a bank fee or a few cents the person wants closed, pass '
        . 'write_off_amount (the company caps it). When the customer paid MORE than the balance, ask the person first, '
        . 'then pass keep_excess_as_credit: the difference stays as the customer\'s money on account.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            ...parent::properties(),
            new ToolProperty(
                name: 'sales_tax_withheld',
                type: PropertyType::NUMBER,
                description: 'Sales tax the customer withheld when paying (ITBIS retenido), in the invoice currency. '
                    . 'Leave out when none.',
                required: false,
            ),
            new ToolProperty(
                name: 'income_tax_withheld',
                type: PropertyType::NUMBER,
                description: 'Income tax the customer withheld when paying (ISR retenido), in the invoice currency. '
                    . 'Leave out when none.',
                required: false,
            ),
            new ToolProperty(
                name: 'write_off_amount',
                type: PropertyType::NUMBER,
                description: 'A small remainder to close without money (a bank fee the wire lost, a rounding '
                    . 'difference). Refused above the company limit. Leave out when none.',
                required: false,
            ),
            new ToolProperty(
                name: 'write_off_reason',
                type: PropertyType::STRING,
                description: 'Why it is written off: bank_fees, discount or small_balance. Defaults to small_balance.',
                required: false,
            ),
            new ToolProperty(
                name: 'keep_excess_as_credit',
                type: PropertyType::BOOLEAN,
                description: 'true to accept more money than the balance and keep the difference as the customer\'s '
                    . 'money on account. Without it, an amount above the balance is refused.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $invoice_id,
        float $amount,
        string $reference,
        ?string $method = null,
        ?float $sales_tax_withheld = null,
        ?float $income_tax_withheld = null,
        ?float $write_off_amount = null,
        ?string $write_off_reason = null,
        ?bool $keep_excess_as_credit = null
    ): array {
        $reason = PaymentWriteOffReasonEnum::tryFrom(strtolower(trim($write_off_reason ?? '')) ?: 'small_balance');

        if ($reason === null) {
            return $this->invalidArgs(
                "\"{$write_off_reason}\" is not a write-off reason.",
                ['applied' => false, 'reason' => 'invalid_write_off_reason'],
                'Use bank_fees, discount or small_balance. The payment was NOT applied.'
            );
        }

        $adjustments = [];

        if (($sales_tax_withheld ?? 0.0) != 0.0) {
            $adjustments[] = PaymentAdjustment::withholding(PaymentWithholdingTypeEnum::SALES_TAX, $sales_tax_withheld);
        }

        if (($income_tax_withheld ?? 0.0) != 0.0) {
            $adjustments[] = PaymentAdjustment::withholding(
                PaymentWithholdingTypeEnum::INCOME_TAX,
                $income_tax_withheld
            );
        }

        if (($write_off_amount ?? 0.0) != 0.0) {
            $adjustments[] = PaymentAdjustment::writeOff($reason, $write_off_amount);
        }

        return $this->applyPayment(
            $invoice_id,
            $amount,
            $reference,
            $method,
            ['adjustments' => $adjustments, 'keep_excess_as_credit' => (bool) $keep_excess_as_credit]
        );
    }

    #[Override]
    protected function noun(): string
    {
        return 'invoice';
    }

    #[Override]
    protected function resolveDocument(int $id): ?BaseModel
    {
        return $this->findTenantRecordById(Invoice::class, $id);
    }

    /**
     * @throws ValidationException
     */
    #[Override]
    protected function allocatePayment(
        BaseModel $document,
        float $amount,
        string $reference,
        PaymentMethodEnum $method,
        array $options = []
    ): Payment {
        /** @var Invoice $document */
        return new AllocateInvoicePaymentAction(
            invoice: $document,
            amountNative: $amount,
            method: $method,
            cashAccountSubType: AccountSubTypeEnum::CASH_CHECKING,
            reference: $reference,
            user: $this->user,
            adjustments: $options['adjustments'] ?? [],
            keepExcessAsCredit: $options['keep_excess_as_credit'] ?? false,
        )->execute()->payment;
    }

    /**
     * @return array{customer_money_on_account?: float}
     */
    #[Override]
    protected function settlement(Payment $payment): array
    {
        $onAccount = $payment->customerCreditAvailable();

        return $onAccount > 0 ? ['customer_money_on_account' => $onAccount] : [];
    }
}
