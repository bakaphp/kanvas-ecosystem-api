<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\SalesOrders\Intake\Actions\DismissWaitingCustomerPoAction;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Own company only, like the list it works from.
 */
#[AgentTool(name: 'Dismiss Waiting Customer PO', category: 'commerce')]
class DismissWaitingCustomerPoTool extends Tool implements RequiresSystemAgent
{
    use HasKanvasContext;
    use ReportsToolOutcome;

    protected string $name = 'dismiss_customer_po_waiting';

    protected ?string $description = 'Takes one customer PO off the list of POs waiting for a person '
        . '(list_customer_pos_waiting), with the reason the person gave: it is not a PO, it is spam, or the '
        . 'customer will send a corrected one. Only when the person asks for it: never dismiss a PO because it is '
        . 'hard to process. Nothing is deleted and nobody is contacted; if the same file is sent again it is read '
        . 'again. To reject a PO that already became a sales order, use cancel_customer_order instead.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'inbox_log_id',
                type: PropertyType::INTEGER,
                description: 'The inbox_log_id of the row, from list_customer_pos_waiting.',
                required: true,
            ),
            new ToolProperty(
                name: 'reason',
                type: PropertyType::STRING,
                description: 'Why it is dismissed, in the person\'s words.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $inbox_log_id, string $reason): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('dismiss a customer PO waiting for a person');
        }

        try {
            $log = new DismissWaitingCustomerPoAction(
                PdfIngestLog::getWaitingCustomerPo($this->app, $this->company, $inbox_log_id),
                $this->user,
                $reason,
            )->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), ['dismissed' => false]);
        }

        return $this->ok([
            'dismissed' => true,
            'inbox_log_id' => $log->getKey(),
            'reason' => $log->rejected_reason,
        ]);
    }
}
