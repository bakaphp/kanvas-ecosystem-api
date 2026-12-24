<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\SendsEmailToPeople;
use Kanvas\Scribe\SalesOrders\Intake\Actions\SendCustomerPoStockNoticeAction;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoStockNotice;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Send Customer PO Stock Notice', category: 'accounting')]
class SendCustomerPoStockNoticeTool extends AbstractCustomerOrderTool implements RequiresSystemAgent
{
    use SendsEmailToPeople;

    protected string $name = 'send_customer_po_stock_notice';

    protected ?string $description = 'For a customer PO waiting for review with lines short of stock. With "send" left '
        . 'out it sends nothing and returns the order as it would be with what is available: show it to the person. '
        . 'Only after they say yes, call it again with send true and "to". "to" takes only the email on file of a '
        . 'person linked to the customer. It does not change the order: change lines with adjust_customer_po_lines.';

    /**
     * @return array<int, ToolProperty|ArrayProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'order_number',
                type: PropertyType::STRING,
                description: 'The sales order number, e.g. SO-000012.',
                required: true,
            ),
            new ToolProperty(
                name: 'send',
                type: PropertyType::BOOLEAN,
                description: 'True only after the person saw the preview and said to send it.',
                required: false,
            ),
            new ArrayProperty(
                name: 'to',
                description: 'The email addresses to send it to, each one on file for a person linked to the customer.',
                required: false,
                items: new ToolProperty(
                    name: 'email',
                    type: PropertyType::STRING,
                    description: 'An email address.',
                    required: true,
                ),
            ),
            new ToolProperty(
                name: 'message',
                type: PropertyType::STRING,
                description: 'An optional note for the customer, added to the email.',
                required: false,
            ),
        ];
    }

    /**
     * @param list<string>|null $to
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        string $order_number,
        ?bool $send = null,
        ?array $to = null,
        ?string $message = null
    ): array {
        $order = $this->salesOrderByNumber($order_number);
        $user = $this->contextUser();

        if ($order === null) {
            return $this->notFound($order_number, 'sent');
        }

        try {
            $preview = [
                'order_number' => $order->order_number,
                'adjusted_order' => new CustomerPoStockNotice()->of($order),
            ];
        } catch (ValidationException $e) {
            return ['sent' => false, 'reason' => 'stock_unknown', 'message' => $e->getMessage()];
        }

        if ($send !== true) {
            return [
                'sent' => false,
                'reason' => 'preview',
                'message' => 'Nothing was sent. Show this to the person and ask who to send it to.',
            ] + $preview;
        }

        // Not resolveCcRecipients(): it also accepts any address on a domain the app allows for CC.
        $onFile = $this->allowedCcContacts($order->customer?->peoples()->pluck('peoples.id')->all() ?? []);
        $asked = array_values(array_unique(array_map(Str::lowerTrim(...), $to ?? [])));
        $refused = array_values(array_diff($asked, array_keys($onFile)));
        $recipients = array_values(array_intersect_key($onFile, array_flip($asked)));

        if ($refused !== [] || $recipients === [] || $user === null) {
            return [
                'sent' => false,
                'reason' => 'recipient_not_allowed',
                'message' => 'Nothing was sent. Give addresses that are on file for a person linked to the customer.',
                'refused' => $refused,
            ];
        }

        try {
            $result = new SendCustomerPoStockNoticeAction(
                order: $order,
                user: $user,
                recipients: $recipients,
                note: $message,
            )->execute();
        } catch (ValidationException $e) {
            return ['sent' => false, 'reason' => 'send_refused', 'message' => $e->getMessage()];
        }

        $failed = $result['failed'] === []
            ? []
            : ['message' => 'Some addresses did not get it. Tell the person; do not retry on your own.'];

        return ['sent' => $result['sent_to'] !== []] + $result + $failed + $preview;
    }
}
