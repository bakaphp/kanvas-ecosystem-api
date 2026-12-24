<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\RequiresTurnConfirmation;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\SendsEmailToPeople;
use Kanvas\Scribe\SalesOrders\Intake\Actions\SendCustomerPoStockNoticeAction;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoStockNotice;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Send Customer PO Stock Notice', category: 'accounting')]
class SendCustomerPoStockNoticeTool extends AbstractCustomerOrderTool implements RequiresSystemAgent
{
    use RequiresTurnConfirmation;
    use SendsEmailToPeople;

    protected string $name = 'send_customer_po_stock_notice';

    protected ?string $description = 'For a customer PO waiting for review with lines short of stock and no price '
        . 'left open. Without "to" it sends nothing and returns the order as it would be with what is available, and '
        . 'the notice already sent if there is one: show that to the person and ask who to send it to. With "to" it '
        . 'sends nothing yet either: it returns a summary and a confirmation_token. Call it again with the same '
        . 'arguments plus the token only after the person says yes in a new message. "to" takes only the email on '
        . 'file of a person linked to the customer. It does not change the order: change lines with '
        . 'adjust_customer_po_lines.';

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
            new ToolProperty(
                name: 'confirmation_token',
                type: PropertyType::STRING,
                description: 'The token a previous call returned; only after the person confirmed.',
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
        ?array $to = null,
        ?string $message = null,
        ?string $confirmation_token = null
    ): array {
        $order = $this->salesOrderByNumber($order_number);

        if ($order === null) {
            return $this->notFound($this->orderNotFound($order_number, 'sent'));
        }

        try {
            $notice = new CustomerPoStockNotice()->of($order);
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), ['sent' => false, 'reason' => 'no_notice']);
        }

        $shown = ['order_number' => $order->order_number, 'adjusted_order' => $notice];
        $preview = $shown + ['already_sent' => $order->get(SendCustomerPoStockNoticeAction::SENT_FIELD)];
        $asked = array_values(array_unique(array_map(Str::lowerTrim(...), $to ?? [])));

        if ($asked === []) {
            return $this->noop(
                ['sent' => false, 'reason' => 'preview'] + $preview,
                'Nothing was sent. Show this to the person and ask who to send it to.'
            );
        }

        // Not resolveCcRecipients(): it also accepts any address on a domain the app allows for CC.
        $onFile = $this->allowedCcContacts($order->customer?->peoples()->pluck('peoples.id')->all() ?? []);
        $refused = array_values(array_diff($asked, array_keys($onFile)));

        if ($refused !== []) {
            return $this->denied(
                'Nothing was sent. Give addresses that are on file for a person linked to the customer.',
                ['sent' => false, 'reason' => 'recipient_not_allowed', 'refused' => $refused]
            );
        }

        $recipients = array_values(array_intersect_key($onFile, array_flip($asked)));
        sort($recipients);
        $note = Str::trimToNull($message);

        // The notice is part of the token, so a yes never covers quantities the person did not see.
        $confirmation = $this->requireConfirmation(
            action: 'send',
            arguments: [
                'order_number' => $order->order_number,
                'to' => $recipients,
                'message' => $note,
                'notice' => $notice,
            ],
            confirmationToken: $confirmation_token,
            summary: "Email the stock notice of {$order->order_number} to " . implode(', ', $recipients) . '.',
        );

        if ($confirmation !== null) {
            return $confirmation + ['sent' => false] + $preview;
        }

        try {
            $result = new SendCustomerPoStockNoticeAction(
                order: $order,
                user: $this->person(),
                recipients: $recipients,
                approved: $notice,
                note: $note,
                agent: $this->contextAgent(),
            )->execute();
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), ['sent' => false, 'reason' => 'send_refused']);
        }

        $payload = ['sent' => $result['sent_to'] !== []] + $result + $shown;

        if ($result['sent_to'] === []) {
            return $this->failed('No address got the notice. Do not retry on your own.', $payload);
        }

        $partly = $result['failed'] === []
            ? null
            : 'Some addresses did not get it. Tell the person; do not retry on your own.';

        return $this->ok($payload, $partly);
    }

    #[Override]
    protected function confirmingUserId(): int
    {
        return $this->person()->getId();
    }

    /** The agent's own user is in the context; the person who says yes is the one in the conversation. */
    private function person(): Users
    {
        return $this->conversationHuman ?? $this->user;
    }
}
