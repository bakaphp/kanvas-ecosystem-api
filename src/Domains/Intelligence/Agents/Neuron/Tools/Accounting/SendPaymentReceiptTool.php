<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\SendsEmailToPeople;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\FindsTenantRecordForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\PaymentReceipts\Actions\SendPaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Send Payment Receipt', category: 'accounting')]
class SendPaymentReceiptTool extends Tool
{
    use FindsTenantRecordForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use SendsEmailToPeople;
    use TrackByInputs;

    protected string $name = 'send_payment_receipt';

    protected ?string $description = 'Emails a payment receipt to the customer as a PDF and records who it went to. '
        . 'Call it with the receipt_id generate_payment_receipt returned. Leave "to" out to send it to the customer\'s '
        . 'billing contacts. You cannot send it to an arbitrary address: every address in "to" must be the email on '
        . 'file of a person linked to the receipt\'s customer (list_organization_people shows them), and one address '
        . 'that is not refuses the whole send. A contact who is not on file is added to the customer first with '
        . 'create_person and link_person_to_organization. It really sends an email, so use it only when the person '
        . 'asks to send the receipt. A receipt can be sent again.';

    /**
     * @return array<int, ToolProperty|ArrayProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'receipt_id',
                type: PropertyType::INTEGER,
                description: 'The receipt_id returned by generate_payment_receipt. Never guess it.',
                required: true,
            ),
            new ArrayProperty(
                name: 'to',
                description: 'The email addresses to send it to, each one on file for a person linked to the '
                    . 'customer. Leave it out to send to the customer\'s billing contacts.',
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
    public function __invoke(int $receipt_id, ?array $to = null, ?string $message = null): array
    {
        $user = $this->contextUser();

        if ($user === null) {
            return $this->failed(
                'No acting user in scope, so the receipt cannot be sent.',
                ['sent' => false, 'reason' => 'no_user_context'],
                'Nothing was sent.'
            );
        }

        $receipt = $this->findTenantRecordById(PaymentReceipt::class, $receipt_id);

        if ($receipt === null) {
            return $this->notFound(
                ['success' => false, 'sent' => false, 'reason' => 'receipt_not_found'],
                "No receipt {$receipt_id} for this company, so nothing was sent. Use the receipt_id "
                . 'generate_payment_receipt returned.'
            );
        }

        ['accepted' => $recipients, 'rejected' => $refused] = $this->resolveCcRecipients(
            $receipt->customer?->peoples()->pluck('peoples.id')->all() ?? [],
            implode(',', $to ?? []),
            ''
        );

        if ($refused !== []) {
            return $this->denied(
                'These addresses are not on file for a person linked to the customer (or that person asked not to be '
                . 'contacted): ' . implode(', ', $refused) . '.',
                ['sent' => false, 'reason' => 'recipient_not_allowed', 'refused' => $refused],
                'Nothing was sent. Tell the person plainly. To send it there, add the contact to the customer first '
                . 'with create_person and link_person_to_organization. Do not send the receipt any other way.'
            );
        }

        try {
            $sent = new SendPaymentReceiptAction(
                receipt: $receipt,
                user: $user,
                recipients: $recipients,
                message: $message,
            )->execute();
        } catch (ValidationException $e) {
            return $this->denied(
                $e->getMessage(),
                ['sent' => false, 'reason' => 'send_refused'],
                'Nothing was sent. Tell the person why.'
            );
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The receipt could not be sent: ' . $e->getMessage(),
                ['sent' => false, 'reason' => 'send_failed'],
                'Nothing was sent. Tell the person; do not retry on your own.'
            );
        }

        return $this->ok([
            'sent' => true,
            'receipt_id' => $sent->getId(),
            'receipt_number' => $sent->receipt_number,
            'sent_to' => $sent->sent_to,
            'sent_at' => $sent->sent_at?->toIso8601String(),
        ]);
    }
}
