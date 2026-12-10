<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Souk;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Souk\Orders\Models\OrderTypes;
use Kanvas\Souk\Payments\Actions\BuildPaymentFailureLossReportAction;
use Kanvas\Souk\Payments\DataTransferObject\PaymentFailureSummaryFilter;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Payment Failure Report', category: 'commerce')]
class PaymentFailureReportTool extends Tool
{
    use HasKanvasContext;
    use TrackByInputs;

    protected string $name = 'payment_failure_report';

    protected ?string $description = 'Why card payments failed and how much was really lost, for the orders of this '
        . 'company. Every failed attempt is attributed to who caused it: customer (insufficient funds, wrong or '
        . 'expired card, abandoned 3DS), bank (issuer declined, failed authentication, card not enrolled in 3DS), '
        . 'gateway (the card processor or its network: outages, risk rules, directory server), platform_error (our '
        . 'bug), platform_protection (our deliberate blocks, e.g. card velocity limit), unconfirmed (timeouts or held '
        . 'for review: the money may have been charged, never call it a decline or a loss) and unclassified. A '
        . 'customer counts as lost when they did not pay within recovery_hours after their last failed attempt; a '
        . 'failed attempt followed by a payment is a recovered customer, not a loss. Shares come against two bases: '
        . 'share_of_failures (who is to blame) and share_of_attempts (weight in the whole operation); '
        . 'share_of_lost_customers and share_of_customers_tried do the same for real losses, with amount_lost in '
        . 'the order currency. Customer vs bank is an estimate from the decline reason: say so when presenting it. '
        . 'incidents lists the days the gateway, a platform error or unconfirmed calls failed at least '
        . 'incident_min_failures times (an outage), with the first and last failure time; always present them as a '
        . 'separate finding before the table, never folded into the totals, and give excluding_incidents as the '
        . 'failure rate of a normal day. Unclassified means the cause was not recorded: never guess it (no '
        . '"abandonment" or "friction" unless a reason says so). '
        . 'Use for "why are payments failing", "what share of the rejections is the bank, the gateway or us", "how '
        . 'many customers did we really lose", "how much money did failed payments cost".';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'order_type',
                type: PropertyType::STRING,
                description: 'Restrict to one order-type name (see list_order_types), e.g. paso_rapido. Omit for all types.',
                required: false,
            ),
            new ToolProperty(
                name: 'since',
                type: PropertyType::STRING,
                description: 'Start of the window, ISO YYYY-MM-DD. Defaults to 30 days ago.',
                required: false,
            ),
            new ToolProperty(
                name: 'until',
                type: PropertyType::STRING,
                description: 'End of the window, ISO YYYY-MM-DD. Defaults to today.',
                required: false,
            ),
            new ToolProperty(
                name: 'recovery_hours',
                type: PropertyType::INTEGER,
                description: 'How long after a failed attempt a payment by the same customer still counts as recovered. Defaults to 24.',
                required: false,
            ),
            new ToolProperty(
                name: 'processor',
                type: PropertyType::STRING,
                description: 'Restrict the attempts to one card processor, e.g. portal or azul. Omit for all.',
                required: false,
            ),
            new ToolProperty(
                name: 'incident_min_failures',
                type: PropertyType::INTEGER,
                description: 'Failures of one gateway or platform cause in a single day that make that day an incident. Defaults to 5.',
                required: false,
            ),
            new ToolProperty(
                name: 'timezone',
                type: PropertyType::STRING,
                description: 'IANA timezone the days are cut in, e.g. "America/Santo_Domingo". Defaults to UTC.',
                required: false,
            ),
        ];
    }

    public function __invoke(
        ?string $order_type = null,
        ?string $since = null,
        ?string $until = null,
        ?int $recovery_hours = null,
        ?string $processor = null,
        ?int $incident_min_failures = null,
        ?string $timezone = null,
    ): array {
        $orderTypeName = Str::trimToNull($order_type);
        $orderType = $orderTypeName !== null ? $this->orderType($orderTypeName) : null;

        if ($orderTypeName !== null && $orderType === null) {
            return [
                'status' => 'error',
                'message' => "Order type {$orderTypeName} does not exist for this company. Use list_order_types to see the valid names.",
            ];
        }

        $zone = Str::trimToNull($timezone) ?? 'UTC';
        $processor = Str::trimToNull($processor);
        $from = $since !== null ? Carbon::parse($since, $zone) : Carbon::now($zone)->subDays(30);
        $to = $until !== null ? Carbon::parse($until, $zone) : Carbon::now($zone);

        return new BuildPaymentFailureLossReportAction(
            filter: new PaymentFailureSummaryFilter(
                app: $this->app,
                company: $this->company,
                from: $from->startOfDay()->utc(),
                to: $to->endOfDay()->utc(),
                orderType: $orderType,
                processor: $processor !== null ? strtolower($processor) : null,
            ),
            recoveryHours: max(1, $recovery_hours ?? 24),
            timezone: $zone,
            incidentMinFailures: max(1, $incident_min_failures ?? 5),
        )->execute();
    }

    private function orderType(string $name): ?OrderTypes
    {
        return OrderTypes::query()
            ->whereKey(OrderTypes::idsForNames($this->app, $this->company, [$name]))
            ->orderByDesc('companies_id')
            ->first();
    }
}
