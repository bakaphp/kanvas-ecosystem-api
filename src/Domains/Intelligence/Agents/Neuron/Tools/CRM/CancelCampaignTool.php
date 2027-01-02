<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\CancelCampaignAction;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\ResolvesCampaignForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\RequiresHumanCaller;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Cancel Campaign', category: 'crm')]
class CancelCampaignTool extends Tool implements RequiresPersonPresent, RequiresSystemAgent
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use RequiresHumanCaller;
    use ResolvesCampaignForTool;
    use TrackByInputs;

    protected string $name = 'cancel_campaign';

    protected ?string $description = 'Stop a campaign (email or text) of this company that has not finished: one that is still being '
        . 'built, waiting for approval, scheduled, paused or already sending. Nothing further goes out and the '
        . 'rows not yet sent are dropped; emails already delivered cannot be recalled, so say how many went out. '
        . 'A finished or already cancelled campaign is refused. Admin-only.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'campaign_id',
                type: PropertyType::INTEGER,
                description: 'The campaign id.',
                required: true,
            ),
        ];
    }

    public function __invoke(?int $campaign_id = null): array
    {
        if ($denied = $this->requireRequestingAdminOrError()) {
            return $this->denied($denied['message']);
        }

        $caller = $this->humanCallerOrDenial(
            'cancel a campaign',
            'Say plainly that the campaign was NOT cancelled. Only a person can ask for this, from their own chat.'
        );

        if (is_array($caller)) {
            return $caller;
        }

        if ($campaign_id === null || $campaign_id <= 0) {
            return $this->invalidArgs('campaign_id is required.');
        }

        $campaign = $this->resolveCampaignOrError($campaign_id);

        if (is_array($campaign)) {
            return $campaign;
        }

        try {
            $cancelled = new CancelCampaignAction($campaign)->execute();
        } catch (ValidationException $e) {
            return $this->denied($e->getMessage(), guidance: 'Say plainly that the campaign was NOT cancelled.');
        } catch (Throwable $e) {
            report($e);

            return $this->failed(
                'The campaign could not be cancelled: ' . $e->getMessage(),
                ['campaign_id' => $campaign_id],
                guidance: 'Say plainly that the campaign was NOT cancelled.'
            );
        }

        return $this->ok(
            [
                'campaign_id' => $cancelled->getId(),
                'campaign_status' => $cancelled->status,
                'sent_before_cancel' => $cancelled->sent_count,
                'skipped' => $cancelled->skipped_count,
            ],
            'Campaign cancelled. Anything already sent stays sent.'
        );
    }
}
