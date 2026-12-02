<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Connectors\SalesAssist\Actions\AssignDealerTagToLeadAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * The one way an agent changes a lead's rooftop. tag_lead refuses those tags because a tag swapped
 * by hand is put back by the rules on the lead's next update; this goes through the action that
 * owns them, which records the choice as a person's and keeps it.
 *
 * Staff only: the rooftop decides whose name, address and hours a customer is given, so a prospect
 * must never be able to steer it.
 */
#[AgentTool(name: 'Set Lead Lot', category: 'crm')]
class SetLeadLotTool extends Tool implements RequiresSystemAgent
{
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use ResolvesLeadForTool;
    use TrackByInputs;

    protected string $name = 'set_lead_lot';

    protected ?string $description = 'Assign a lead to another lot (dealership location) when the person you are working with '
        . 'tells you the lot on record is wrong. Call it ONLY after they named the lot themselves: never choose one for '
        . 'them, never infer it from the salesperson or the vehicle. The lot must be one of the company\'s lots; an '
        . 'unknown name is refused with the list of valid ones. The change is kept until a person changes it again.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: PropertyType::INTEGER,
                description: 'The id of the lead.',
                required: true,
            ),
            new ToolProperty(
                name: 'lot',
                type: PropertyType::STRING,
                description: 'The lot the person asked for, by name.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $lead_id, string $lot): array
    {
        // A scheduled or worker turn has nobody who could have named a lot.
        $caller = $this->humanCallerOrDenial('change the lot', 'Say plainly that the lot was NOT changed.');

        if (is_array($caller)) {
            return $caller;
        }

        $lead = $this->resolveLeadOrError($lead_id);

        if (is_array($lead)) {
            return $lead;
        }

        $lots = AssignDealerTagToLeadAction::dealerTags($lead->company);

        if ($lots === []) {
            return $this->denied(
                'This company has a single location, so there is no lot to assign.',
                guidance: 'Say that nothing was changed.'
            );
        }

        try {
            $assigned = new AssignDealerTagToLeadAction($lead)->assignManually($lot);
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The lot could not be changed right now.',
                guidance: 'Say plainly that the lot was NOT changed and offer to try again. Do not send the message yet.'
            );
        }

        if ($assigned === null) {
            return $this->invalidArgs(
                sprintf('"%s" is not one of this company\'s lots, so nothing was changed.', trim($lot)),
                ['available_lots' => $lots],
                'Ask the person which of the available lots they meant, then call this again.'
            );
        }

        if ($assigned['previous'] === $assigned['tag']) {
            return $this->noop(
                ['lead_id' => $lead->getId(), 'lot' => $assigned['tag']],
                'The lead was already on this lot, so nothing changed.'
            );
        }

        return $this->ok(
            ['lead_id' => $lead->getId(), 'lot' => $assigned['tag'], 'previous_lot' => $assigned['previous']],
            'Use this lot\'s details for the message you are about to send.'
        );
    }
}
