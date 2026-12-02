<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ParsesSpokenPaymentMethod;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsRepeatCalls;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Models\BaseModel;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use RuntimeException;

/**
 * Shared body for applying AP/AR payments. Kanvas owns payment allocation; configured workflows
 * handle any external synchronization after the ledger transaction completes.
 *
 * Naming (LLM param, result keys, reasons, prose) is derived from noun() so 'bill'/'invoice' can't drift.
 *
 * Two guards. A remittance is applied one row at a time, so the run budget is keyed by inputs or the
 * 11th distinct payment aborts the turn with ten already posted (KANVAS-ECOSYSTEM-6P5). And the same
 * document, amount and reference twice in one turn is a duplicate, never an intent, so the repeat gets
 * the first call's result back. Every non-applied result carries `success: false` so it is not
 * remembered: a miss or a refusal must never be replayed as "already applied".
 */
abstract class AbstractApplyPaymentTool extends Tool
{
    use FindsTenantRecordForTool;
    use GuardsRepeatCalls;
    use HasKanvasContext;
    use ParsesSpokenPaymentMethod;
    use ReportsToolOutcome;
    use TrackByInputs;

    public function __construct()
    {
        $this->initRepeatGuard();
    }

    /** 'bill' | 'invoice' — drives the document id parameter/result key and messages. */
    abstract protected function noun(): string;

    abstract protected function resolveDocument(int $id): ?BaseModel;

    /**
     * @param array<string, mixed> $options what the subclass's own extra parameters asked for
     */
    abstract protected function allocatePayment(
        BaseModel $document,
        float $amount,
        string $reference,
        PaymentMethodEnum $method,
        array $options = []
    ): Payment;

    /**
     * What the payment did beyond lowering the balance, for the result. Nothing by default.
     *
     * @return array<string, mixed>
     */
    protected function settlement(Payment $payment): array
    {
        return [];
    }

    /**
     * @return array{remaining_balance: float, document_status: string}
     */
    protected function refreshedState(BaseModel $document): array
    {
        $fresh = $document->fresh();

        return [
            'remaining_balance' => $fresh->balance_due_native,
            'document_status' => $fresh->document_status->value,
        ];
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        $noun = $this->noun();

        return [
            new ToolProperty(
                name: $noun . '_id',
                type: PropertyType::INTEGER,
                description: "The Kanvas {$noun} id to apply the payment against.",
                required: true,
            ),
            new ToolProperty(
                name: 'amount',
                type: PropertyType::NUMBER,
                description: "Payment amount. Must not exceed the {$noun}'s remaining balance.",
                required: true,
            ),
            new ToolProperty(
                name: 'reference',
                type: PropertyType::STRING,
                description: 'Payment reference (check number, wire ref, etc).',
                required: true,
            ),
            new ToolProperty(
                name: 'method',
                type: PropertyType::STRING,
                description: 'How the money moved, as the person said it: wire, ach, check, cash or card. Pass what they '
                    . 'said ("bank transfer" and "transferencia" are wire); defaults to check only when they named none.',
                required: false,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $options handed to allocatePayment() as they are
     *
     * @return array<string, mixed>
     */
    protected function applyPayment(
        int $id,
        float $amount,
        string $reference,
        ?string $method = null,
        array $options = []
    ): array {
        $noun = $this->noun();
        $paymentMethod = $this->spokenPaymentMethod($method);

        if ($paymentMethod === null) {
            return $this->invalidArgs(
                "Unknown payment method \"{$method}\".",
                [
                    'applied' => false,
                    'reason' => 'invalid_method',
                    'message' => $this->unknownPaymentMethodMessage($method),
                ],
                guidance: 'The payment was NOT applied.',
            );
        }

        return $this->oncePerTurn(
            [$noun . '_id' => $id, 'amount' => $amount, 'reference' => $reference],
            fn (): array => $this->allocateOnce(
                $id,
                $amount,
                $reference,
                $paymentMethod,
                $options
            ),
            note: "This exact payment (same {$noun}, amount and reference) was already applied earlier in "
                . 'this turn and is recorded ONCE. Nothing was posted now. Do not call this again — report '
                . 'the payment shown here.',
            rememberFailures: false,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function allocateOnce(
        int $id,
        float $amount,
        string $reference,
        PaymentMethodEnum $method,
        array $options
    ): array {
        $noun = $this->noun();
        $idKey = $noun . '_id';

        $document = $this->resolveDocument($id);

        if ($document === null) {
            return $this->notFound([
                'success' => false,
                'applied' => false,
                'reason' => $noun . '_not_found',
                'message' => "No {$noun} with id {$id} for this app/company.",
            ]);
        }

        try {
            $payment = $this->allocatePayment(
                $document,
                $amount,
                $reference,
                $method,
                $options
            );
        } catch (RuntimeException | ValidationException $e) {
            return $this->invalidArgs(
                $e->getMessage(),
                [
                    'applied' => false,
                    'reason' => 'allocation_failed',
                    'message' => $e->getMessage(),
                ],
                guidance: 'The payment was NOT applied.',
            );
        }

        return $this->ok([
            'applied' => true,
            $idKey => $document->getId(),
            'payment_id' => $payment->getId(),
            'amount' => $amount,
            'payment_ref' => $reference,
            'method' => $method->value,
            ...$this->refreshedState($document),
            ...$this->settlement($payment),
            'next' => 'Payment allocated in Kanvas. Any external synchronization is handled by configured '
                . 'workflow activities.',
        ]);
    }
}
