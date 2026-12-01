<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ParsesSpokenPaymentMethod;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsRepeatCalls;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesOrganizationForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Payments\Actions\RecordCustomerPrepaymentAction;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Record Customer Prepayment', category: 'accounting')]
class RecordCustomerPrepaymentTool extends Tool
{
    use GuardsRepeatCalls;
    use ParsesSpokenPaymentMethod;
    use ReportsToolOutcome;
    use ResolvesOrganizationForTool;
    use TrackByInputs;

    protected string $name = 'record_customer_prepayment';

    protected ?string $description = 'Records money a customer paid BEFORE there is an invoice for it (a deposit, an '
        . 'advance). It is kept as the customer\'s money on account until apply_customer_money_on_account puts it on '
        . 'an invoice. When the invoice already exists, use apply_ar_payment instead. Only call when the person tells '
        . 'you real money came in, with the amount and currency they stated.';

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
                name: 'amount',
                type: PropertyType::NUMBER,
                description: 'The money that arrived.',
                required: true,
            ),
            new ToolProperty(
                name: 'currency',
                type: PropertyType::STRING,
                description: 'Its ISO currency code, e.g. USD or DOP.',
                required: true,
            ),
            new ToolProperty(
                name: 'reference',
                type: PropertyType::STRING,
                description: 'Payment reference (check number, wire ref, etc).',
                required: true,
            ),
            new ToolProperty(
                name: 'customer_id',
                type: PropertyType::INTEGER,
                description: 'The customer organization id. Pass it or customer_name.',
                required: false,
            ),
            new ToolProperty(
                name: 'customer_name',
                type: PropertyType::STRING,
                description: 'The customer name, when the id is not known.',
                required: false,
            ),
            new ToolProperty(
                name: 'method',
                type: PropertyType::STRING,
                description: 'How the money moved: wire, ach, check, cash or card. Defaults to check only when the '
                    . 'person named none.',
                required: false,
            ),
            new ToolProperty(
                name: 'paid_on',
                type: PropertyType::STRING,
                description: 'The day the money came in as YYYY-MM-DD. Defaults to today.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        float $amount,
        string $currency,
        string $reference,
        ?int $customer_id = null,
        ?string $customer_name = null,
        ?string $method = null,
        ?string $paid_on = null
    ): array {
        $customer = $this->resolveOrganization($customer_id, $customer_name);

        if (is_array($customer)) {
            return $customer;
        }

        $paymentMethod = $this->spokenPaymentMethod($method);

        if ($paymentMethod === null) {
            return $this->invalidArgs(
                $this->unknownPaymentMethodMessage($method),
                guidance: 'Nothing was recorded.'
            );
        }

        try {
            $paidAt = $paid_on === null || trim($paid_on) === '' ? null : Carbon::parse($paid_on);
        } catch (InvalidFormatException) {
            return $this->invalidArgs(
                "\"{$paid_on}\" is not a date.",
                guidance: 'Pass paid_on as YYYY-MM-DD, or leave it out. Nothing was recorded.'
            );
        }

        return $this->oncePerTurn(
            ['customer_id' => $customer->getId(), 'amount' => $amount, 'reference' => $reference],
            function () use ($customer, $amount, $currency, $reference, $paymentMethod, $paidAt): array {
                try {
                    $payment = new RecordCustomerPrepaymentAction(
                        customer: $customer,
                        amountNative: $amount,
                        currency: $currency,
                        method: $paymentMethod,
                        reference: $reference,
                        paidAt: $paidAt,
                        user: $this->user,
                    )->execute();
                } catch (ValidationException $e) {
                    return $this->denied($e->getMessage(), guidance: 'Nothing was recorded. Tell the person why.');
                } catch (Throwable $e) {
                    report($e);

                    return $this->failed(
                        'The prepayment could not be recorded: ' . $e->getMessage(),
                        guidance: 'Nothing changed on the books. Tell the person; do not retry on your own.'
                    );
                }

                return $this->ok(
                    [
                        'payment_id' => $payment->getId(),
                        'customer_id' => $customer->getId(),
                        'customer' => $customer->name,
                        'amount' => (float) $payment->amount_native,
                        'currency' => $payment->currency,
                        'method' => $paymentMethod->value,
                        'reference' => $reference,
                    ],
                    'The money is on the customer\'s account. Use this payment_id with '
                    . 'apply_customer_money_on_account once there is an invoice to pay with it.'
                );
            },
            note: 'This exact prepayment (same customer, amount and reference) was already recorded earlier in this '
                . 'turn, ONCE. Nothing was posted now. Do not call this again.',
            rememberFailures: false,
        );
    }
}
