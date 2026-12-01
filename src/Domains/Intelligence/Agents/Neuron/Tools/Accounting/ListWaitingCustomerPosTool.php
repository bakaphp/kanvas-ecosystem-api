<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Own company only, never a read grant: every row hands back a file id that submit_customer_po then reads.
 */
#[AgentTool(name: 'List Waiting Customer POs', category: 'commerce')]
class ListWaitingCustomerPosTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;

    protected string $name = 'list_customer_pos_waiting';

    protected ?string $description = 'Lists the customer purchase orders that reached the PO mailbox and did NOT '
        . 'become a sales order, with why: the client could not be told from the PO or the sender, the file could '
        . 'not be read, or the intake failed. Use it when someone asks what POs are pending or stuck, or names one '
        . '("the PO Julie forwarded is from Acme Art"). To process one, ask the person which customer it is from '
        . 'unless they said so, find that customer with find_customer, then call submit_customer_po with the row\'s '
        . 'filesystem_id and sender_email and the customer_organization_id. A row leaves this list once its sales '
        . 'order exists. Never pick the customer yourself. Read-only.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max POs to return, oldest first. Default 25, max 100.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(?int $limit = null): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('list the customer POs waiting for a person');
        }

        $waiting = PdfIngestLog::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->waitingCustomerPo()
            ->with('filesystem')
            ->orderBy('id')
            ->limit(max(1, min(100, $limit ?? 25)))
            ->get();

        if ($waiting->isEmpty()) {
            return $this->noop(
                [
                    'count' => 0,
                    'waiting' => [],
                    'message' => 'No customer PO is waiting for a person.',
                ],
                guidance: 'Say so. Do not call again in this turn.'
            );
        }

        return $this->ok(
            [
                'count' => $waiting->count(),
                'waiting' => $waiting
                    ->map(fn (PdfIngestLog $log): array => [
                        'inbox_log_id' => $log->getKey(),
                        'received_at' => $log->created_at?->toIso8601String(),
                        'sender_email' => $log->from_email,
                        'subject' => $log->subject,
                        'file_name' => $log->filesystem?->name,
                        'filesystem_id' => $log->filesystem_id,
                        'waiting_for' => $log->rejected_reason,
                    ])
                    ->all(),
            ],
            'Tell the person what each PO is waiting for, naming it by its sender, subject and file name. '
                . 'filesystem_id is for your call to submit_customer_po only: never show it to the person. A PO is '
                . 'processed with submit_customer_po once they say which customer it is from.'
        );
    }
}
