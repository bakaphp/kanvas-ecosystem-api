<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\AddPeopleToCampaignAction;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\TakesCampaignRecipients;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\GuardsAdminForTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use Override;
use Throwable;

/**
 * Appends more people (no lead) to a campaign already created by create_lead_campaign — only
 * while that campaign is still scheduled for a future time. A campaign already sending or sent
 * has already handed its recipient list to the fan-out job; call create_lead_campaign again to
 * start a new one for those people instead.
 */
#[AgentTool(name: 'Add People To Campaign', category: 'crm')]
class AddPeopleToCampaignTool extends Tool
{
    use GuardsAdminForTool;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use TakesCampaignRecipients;

    protected string $name = 'add_people_to_campaign';

    protected ?string $description = 'Add more people to an existing EMAIL campaign created by create_lead_campaign, '
        . 'identified by its campaign_id — only works while that campaign is still scheduled for a future time. '
        . 'A campaign that is already sending or already sent cannot be appended to; call create_lead_campaign again '
        . 'to start a new one for those people instead. Re-verifies eligibility the same way create_lead_campaign '
        . 'does (opted-out / do-not-contact / undeliverable / already-in-this-campaign are excluded). Pass people_ids '
        . 'for people with nothing of their own, recipients ({person_id, variables, attachment_urls}) for people '
        . 'with their own values or files. A campaign that paired files to people needs each added person\'s own '
        . 'file in recipients[].attachment_urls, or that person is excluded as missing_attachment. Admin-only.';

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
                description: 'The id of the existing, still-scheduled campaign to add people to.',
                required: true,
            ),
            new ArrayProperty(
                name: 'people_ids',
                description: 'Additional people ids to add. Give these, recipients, or both.',
                required: false,
                items: new ToolProperty(name: 'person_id', type: PropertyType::INTEGER, description: 'A person id.'),
            ),
            $this->recipientsProperty(
                'People to add with their own template values or files, one entry per person.',
                required: false,
            ),
        ];
    }

    /**
     * @param  list<int>|null  $people_ids
     * @param  list<array<string, mixed>>|null  $recipients
     *
     * @return array<string, mixed>
     */
    public function __invoke(int $campaign_id, ?array $people_ids = null, ?array $recipients = null): array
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
            $people = $this->campaignPeople($recipients ?? [], $people_ids ?? []);
            if ($people === []) {
                $message = 'Provide at least one valid person id, in people_ids or recipients.';

                return $this->invalidArgs($message, ['status' => 'error', 'message' => $message]);
            }
            $result = new AddPeopleToCampaignAction($campaign, $people)->execute();
        } catch (ValidationException $e) {
            return $this->invalidArgs($e->getMessage(), ['status' => 'error', 'message' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);
            $message = 'Could not add people to the campaign: ' . $e->getMessage();

            return $this->failed($message, ['status' => 'error', 'message' => $message]);
        }

        $excluded = $result['audience']->excluded;
        if ($result['audience']->isEmpty()) {
            return $this->noop(
                [
                    'status' => 'error',
                    'message' => 'None of the given people are eligible to add to this campaign.',
                    'excluded' => $excluded,
                ],
                'Nobody was added. Tell the user which people and why (see excluded[].compliance_status).',
            );
        }

        return $this->ok(
            [
                'status' => 'success',
                'campaign_id' => $campaign->getId(),
                'added' => $result['added'],
                'already_in_campaign' => $result['already_in_campaign'],
                'excluded' => $excluded,
            ],
            $this->buildNote($result['added'], $result['already_in_campaign'], $excluded),
        );
    }

    /**
     * @param  list<int>  $alreadyInCampaign
     * @param  array<int, array<string, mixed>>  $excluded
     */
    private function buildNote(int $added, array $alreadyInCampaign, array $excluded): string
    {
        $note = "{$added} new recipient(s) added to the campaign.";

        if ($alreadyInCampaign !== []) {
            $note .= ' ' . count($alreadyInCampaign) . ' of the given ids were already in this campaign and were skipped (not duplicated).';
        }

        if ($excluded !== []) {
            $note .= ' ' . count($excluded) . ' of the given people were excluded and will NOT receive this email — '
                . 'always tell the user which ones and why (see excluded[].compliance_status; no_contact_info means '
                . 'that person has no email on file).';
        }

        return $note;
    }
}
