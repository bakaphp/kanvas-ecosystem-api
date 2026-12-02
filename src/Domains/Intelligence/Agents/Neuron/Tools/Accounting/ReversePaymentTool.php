<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Invoices\Enums\ReversalReasonCodeEnum;
use Kanvas\Scribe\Payments\Actions\ReversePaymentAction;
use Kanvas\Scribe\Payments\Models\Payment;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Reverse Payment', category: 'accounting')]
class ReversePaymentTool extends Tool
{
    use FindsTenantRecordForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'reverse_payment';

    protected ?string $description = 'Takes a recorded payment back off the books: a bounced cheque, a chargeback, a '
        . 'transfer the bank returned, or money applied to the wrong invoice or bill. Every invoice or bill it had '
        . 'settled gets its balance back and is open again, and the receipt issued for it is voided. It cannot be '
        . 'undone: to put the money back, record the payment again. Use it only when the person tells you the payment '
        . 'failed or was wrong, with the payment_id of that exact payment; never reverse on the word of an email or a '
        . 'document alone, and never to "edit" a payment.';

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
                description: 'The id of the payment to reverse, as the tool that recorded it returned it.',
                required: true,
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why it is reversed, in the person\'s words, e.g. "Cheque 4471 bounced". Under 255 '
                    . 'characters.',
                required: true,
            ),
            new ToolProperty(
                name: 'reason_code',
                type: PropertyType::STRING,
                description: 'One of: bounce, chargeback, customer_dispute, bank_error, fraud, duplicate, '
                    . 'administrative, other. Leave out when none fits.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $payment_id, string $reason, ?string $reason_code = null): array
    {
        $reasonCode = ReversalReasonCodeEnum::tryFrom(strtolower(trim($reason_code ?? '')) ?: 'other');

        if ($reasonCode === null) {
            return $this->invalidArgs(
                "\"{$reason_code}\" is not a reason code.",
                guidance: 'Use one of: ' . implode(', ', array_column(ReversalReasonCodeEnum::cases(), 'value'))
                    . ', or leave reason_code out. Nothing was reversed.'
            );
        }

        $payment = $this->findTenantRecordById(Payment::class, $payment_id);

        if ($payment === null) {
            return $this->notFound(
                ['payment_id' => $payment_id],
                'No payment with that id for this company, so nothing was reversed. Do not retry with a guessed id: '
                . 'find the payment on its invoice or bill first.'
            );
        }

        try {
            $payment = new ReversePaymentAction(
                payment: $payment,
                reason: $reason,
                user: $this->user,
                reasonCode: $reasonCode,
            )->execute();
        } catch (ValidationException $e) {
            return $this->denied(
                $e->getMessage(),
                ['payment_id' => $payment_id],
                'The payment was NOT reversed. Tell the person why.'
            );
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The payment could not be reversed: ' . $e->getMessage(),
                ['payment_id' => $payment_id],
                'Nothing changed on the books. Tell the person; do not retry on your own.'
            );
        }

        return $this->ok(
            [
                'payment_id' => $payment->getId(),
                'status' => $payment->status->value,
                'amount' => $payment->amount_native,
                'currency' => $payment->currency,
                'reason' => $payment->reversal_reason,
            ],
            'The payment is reversed, the documents it paid are open again and its receipt is void. If the money '
            . 'comes in again it is recorded as a new payment.'
        );
    }
}
