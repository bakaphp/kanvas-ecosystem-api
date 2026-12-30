<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\RetryCampaignAction;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

#[AgentTool(name: 'Retry Lead Campaign', category: 'crm')]
class RetryLeadCampaignTool extends Tool
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use TrackByInputs;

    protected string $name = 'retry_lead_campaign';

    protected ?string $description = 'Send a finished campaign again to the recipients whose send failed or was cut off '
        . 'and certainly never left (for example a missing template or a connection that was off). Recipients whose '
        . 'email may already have reached them are NOT resent and come back in left_alone: tell the user who they '
        . 'are. Only for a campaign that has finished sending (status sent or failed), identified by campaign_id '
        . 'from get_batch_history. '
        . 'Fix the cause first, or the retry fails the same way. Admin-only.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'campaign_id',
                type: PropertyType::INTEGER,
                description: 'The id of the finished campaign to retry.',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(int $campaign_id): array
    {
        if ($denied = $this->requireAdminOrError()) {
            return $this->denied($denied['message'], ['status' => 'error', 'message' => $denied['message']]);
        }

        $campaign = Campaign::ofCompany($campaign_id, $this->company, $this->app);
        if ($campaign === null) {
            $message = "No campaign found with id {$campaign_id} for this company.";

            return $this->notFound(['status' => 'error', 'message' => $message], $message);
        }

        try {
            $result = new RetryCampaignAction($campaign)->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), ['status' => 'error', 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $message = 'Could not retry the campaign: ' . $e->getMessage();

            return $this->failed($message, ['status' => 'error', 'message' => $message]);
        }

        $leftAlone = $result['left_alone']->map(static fn (CampaignRecipient $recipient): array => [
            'people_id' => $recipient->peoples_id,
            'lead_id' => $recipient->leads_id,
            'name' => $recipient->people?->getName(),
        ])->all();

        $payload = ['campaign_id' => $campaign->getId(), 'retried' => $result['retried'], 'left_alone' => $leftAlone];
        if ($result['retried'] === 0) {
            return $this->noop(
                ['status' => 'error', ...$payload],
                'Nothing was sent again: the campaign has no failed recipient that is safe to resend.',
            );
        }

        return $this->ok(
            ['status' => 'success', ...$payload],
            "{$result['retried']} recipient(s) queued to be sent again.",
        );
    }
}
