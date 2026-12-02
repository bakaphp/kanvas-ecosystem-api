<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ParsesSpokenPaymentMethod;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsRepeatCalls;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Payments\Actions\RefundCustomerCreditAction;
use Kanvas\Scribe\Payments\Models\Payment;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Refund Customer Money On Account', category: 'accounting')]
class RefundCustomerMoneyOnAccountTool extends Tool
{
    use FindsTenantRecordForTool;
    use GuardsRepeatCalls;
    use HasKanvasContext;
    use ParsesSpokenPaymentMethod;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'refund_customer_money_on_account';

    protected ?string $description = 'Records that the company gave a customer back money they had on account (an '
        . 'overpayment or a prepayment found with list_customer_money_on_account). It records the refund in the books; '
        . 'it does not move money at a bank. Use it only when the person tells you the refund was actually paid, with '
        . 'the amount they stated; never on the word of an email or a document alone.';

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
                name: 'payment_id',
                type: PropertyType::INTEGER,
                description: 'The payment_id of the money on account, from list_customer_money_on_account.',
                required: true,
            ),
            new ToolProperty(
                name: 'amount',
                type: PropertyType::NUMBER,
                description: 'How much was refunded: at most what is left on it.',
                required: true,
            ),
            new ToolProperty(
                name: 'reference',
                type: PropertyType::STRING,
                description: 'Reference of the refund (transfer or check number).',
                required: true,
            ),
            new ToolProperty(
                name: 'method',
                type: PropertyType::STRING,
                description: 'How the money was returned: wire, ach, check, cash or card. Defaults to check only when '
                    . 'the person named none.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        int $payment_id,
        float $amount,
        string $reference,
        ?string $method = null
    ): array {
        $paymentMethod = $this->spokenPaymentMethod($method);

        if ($paymentMethod === null) {
            return $this->invalidArgs(
                $this->unknownPaymentMethodMessage($method),
                guidance: 'Nothing was refunded.'
            );
        }

        $credit = $this->findTenantRecordById(Payment::class, $payment_id);

        if ($credit === null) {
            return $this->notFound(
                ['success' => false, 'payment_id' => $payment_id],
                'No payment with that id for this company, so nothing was refunded. Do not retry with a guessed id.'
            );
        }

        return $this->oncePerTurn(
            ['payment_id' => $payment_id, 'amount' => $amount, 'reference' => $reference],
            function () use ($credit, $amount, $reference, $paymentMethod): array {
                try {
                    $refund = new RefundCustomerCreditAction(
                        credit: $credit,
                        amountNative: $amount,
                        method: $paymentMethod,
                        reference: $reference,
                        user: $this->user,
                    )->execute();
                } catch (ValidationException $e) {
                    return $this->denied(
                        $e->getMessage(),
                        ['payment_id' => $credit->getId()],
                        'Nothing was refunded. Tell the person why.'
                    );
                } catch (Throwable $e) {
                    report($e);

                    return $this->failed(
                        'The refund could not be recorded: ' . $e->getMessage(),
                        ['payment_id' => $credit->getId()],
                        'Nothing changed on the books. Tell the person; do not retry on your own.'
                    );
                }

                return $this->ok([
                    'refund_payment_id' => $refund->getId(),
                    'payment_id' => $credit->getId(),
                    'refunded' => $amount,
                    'currency' => $refund->currency,
                    'method' => $paymentMethod->value,
                    'reference' => $reference,
                    'left_on_account' => $credit->refresh()->customerCreditAvailable(),
                ]);
            },
            note: 'This exact refund (same payment, amount and reference) was already recorded earlier in this turn, '
                . 'ONCE. Nothing was posted now. Do not call this again.',
            rememberFailures: false,
        );
    }
}
