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
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use Override;
use Throwable;

#[AgentTool(name: 'Retry Lead Campaign', category: 'crm')]
class RetryLeadCampaignTool extends Tool
{
    use GuardsAdminForTool;
    use HasKanvasContext;

    protected string $name = 'retry_lead_campaign';

    protected ?string $description = 'Send a finished campaign again to the recipients whose send failed and certainly '
        . 'never left (for example a missing template or a connection that was off). Recipients whose email may already have '
        . 'reached them are NOT resent and come back in left_alone: tell the user who they are. Only for a campaign '
        . 'that has finished sending (status sent or failed), identified by campaign_id from get_batch_history. '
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
            return ['status' => 'error', 'message' => $denied['message']];
        }

        $campaign = Campaign::query()
            ->where('id', $campaign_id)
            ->fromApp($this->app)
            ->fromCompany($this->company)
            ->first();
        if ($campaign === null) {
            return ['status' => 'error', 'message' => "No campaign found with id {$campaign_id} for this company."];
        }

        try {
            $result = new RetryCampaignAction($campaign)->execute();
        } catch (ValidationException $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'error', 'message' => 'Could not retry the campaign: ' . $e->getMessage()];
        }

        $leftAlone = $result['left_alone']->map(static fn (CampaignRecipient $recipient): array => [
            'people_id' => $recipient->peoples_id,
            'lead_id' => $recipient->leads_id,
            'name' => $recipient->people?->getName(),
        ])->all();

        return [
            'status' => $result['retried'] > 0 ? 'success' : 'error',
            'campaign_id' => $campaign->getId(),
            'retried' => $result['retried'],
            'left_alone' => $leftAlone,
            'note' => $result['retried'] > 0
                ? "{$result['retried']} recipient(s) queued to be sent again."
                : 'Nothing was sent again: the campaign has no failed recipient that is safe to resend.',
        ];
    }
}
