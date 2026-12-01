<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsRepeatCalls;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Payments\Actions\ApplyCustomerCreditAction;
use Kanvas\Scribe\Payments\Models\Payment;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use RuntimeException;
use Throwable;

#[AgentTool(name: 'Apply Customer Money On Account', category: 'accounting')]
class ApplyCustomerMoneyOnAccountTool extends Tool
{
    use FindsTenantRecordForTool;
    use GuardsRepeatCalls;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'apply_customer_money_on_account';

    protected ?string $description = 'Pays an invoice with money the customer already has with the company (an '
        . 'overpayment or a prepayment found with list_customer_money_on_account). No new money is recorded: it only '
        . 'moves what is on account onto the invoice. The invoice must belong to the same customer and be in the same '
        . 'currency. Only call when the person asks to use that money on that invoice.';

    public function __construct()
    {
        $this->initRepeatGuard();
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'invoice_id',
                type: PropertyType::INTEGER,
                description: 'The Kanvas invoice id to pay.',
                required: true,
            ),
            new ToolProperty(
                name: 'payment_id',
                type: PropertyType::INTEGER,
                description: 'The payment_id of the money on account, from list_customer_money_on_account.',
                required: true,
            ),
            new ToolProperty(
                name: 'amount',
                type: PropertyType::NUMBER,
                description: 'How much of it to apply: at most what is left on it and at most the invoice balance.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $invoice_id, int $payment_id, float $amount): array
    {
        return $this->oncePerTurn(
            ['invoice_id' => $invoice_id, 'payment_id' => $payment_id, 'amount' => $amount],
            fn (): array => $this->applyOnce($invoice_id, $payment_id, $amount),
            note: 'This exact application was already made earlier in this turn and is recorded ONCE. Nothing was '
                . 'posted now. Do not call this again.',
            rememberFailures: false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applyOnce(int $invoiceId, int $paymentId, float $amount): array
    {
        $invoice = $this->findTenantRecordById(Invoice::class, $invoiceId);
        $credit = $this->findTenantRecordById(Payment::class, $paymentId);

        if ($invoice === null || $credit === null) {
            return $this->notFound(
                ['success' => false, 'invoice_id' => $invoiceId, 'payment_id' => $paymentId],
                ($invoice === null ? "No invoice {$invoiceId}" : "No payment {$paymentId}") . ' for this company, so '
                . 'nothing was applied. Do not retry with a guessed id.'
            );
        }

        try {
            new ApplyCustomerCreditAction(
                invoice: $invoice,
                credit: $credit,
                amountNative: $amount,
                user: $this->user,
            )->execute();
        } catch (ValidationException | RuntimeException $e) {
            return $this->denied(
                $e->getMessage(),
                ['invoice_id' => $invoiceId, 'payment_id' => $paymentId],
                'Nothing was applied. Tell the person why.'
            );
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The money on account could not be applied: ' . $e->getMessage(),
                ['invoice_id' => $invoiceId, 'payment_id' => $paymentId],
                'Nothing changed on the books. Tell the person; do not retry on your own.'
            );
        }

        $invoice->refresh();

        return $this->ok([
            'invoice_id' => $invoice->getId(),
            'payment_id' => $credit->getId(),
            'applied' => $amount,
            'currency' => $invoice->currency,
            'remaining_balance' => $invoice->balance_due_native,
            'document_status' => $invoice->document_status->value,
            'left_on_account' => $credit->refresh()->customerCreditAvailable(),
        ]);
    }
}
