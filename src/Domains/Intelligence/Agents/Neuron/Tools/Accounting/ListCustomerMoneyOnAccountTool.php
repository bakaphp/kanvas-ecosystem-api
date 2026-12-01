<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Money;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesOrganizationForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'List Customer Money On Account', category: 'accounting')]
class ListCustomerMoneyOnAccountTool extends Tool
{
    use ReportsToolOutcome;
    use ResolvesOrganizationForTool;
    use TrackByInputs;

    protected string $name = 'list_customer_money_on_account';

    protected ?string $description = 'Lists the money a customer has with the company that no invoice has taken yet: '
        . 'what they paid beyond an invoice (overpayment) and what they paid before one existed (prepayment), with '
        . 'how much of each is left. Use it before applying or refunding that money, and when the person asks whether '
        . 'a customer has a balance in their favour. This is NOT the credit limit (that is check_customer_credit).';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $customer_id = null, ?string $customer_name = null): array
    {
        $customer = $this->resolveOrganization($customer_id, $customer_name);

        if (is_array($customer)) {
            return $customer;
        }

        $credits = new CustomerCreditService();
        $rows = $credits->forCustomer($this->app, $this->company, (int) $customer->getId())
            ->map(static fn (Payment $payment): array => [
                'payment_id' => $payment->getId(),
                'received_on' => $payment->payment_date?->toDateString(),
                'kind' => $credits->account($payment) === AccountSubTypeEnum::CUSTOMER_PREPAYMENTS
                    ? 'prepayment'
                    : 'overpayment',
                'currency' => $payment->currency,
                'paid' => (float) $payment->amount_native,
                'left' => $credits->availableNative($payment),
                'reference' => $payment->reference,
            ])
            ->all();

        if ($rows === []) {
            return $this->ok(
                [
                    'customer_id' => $customer->getId(),
                    'customer' => $customer->name,
                    'count' => 0,
                    'money_on_account' => [],
                ],
                'This customer has no money on account. Asking again will give the same answer.'
            );
        }

        $totals = [];

        foreach ($rows as $row) {
            $totals[$row['currency']] = Money::stored(
                Money::of($totals[$row['currency']] ?? 0)->plus(Money::of($row['left']))
            );
        }

        return $this->ok(
            [
                'customer_id' => $customer->getId(),
                'customer' => $customer->name,
                'count' => count($rows),
                'left_by_currency' => $totals,
                'money_on_account' => $rows,
            ],
            'Each row pays invoices of this customer in its own currency only. Use its payment_id with '
            . 'apply_customer_money_on_account; never add amounts of different currencies together.'
        );
    }
}
