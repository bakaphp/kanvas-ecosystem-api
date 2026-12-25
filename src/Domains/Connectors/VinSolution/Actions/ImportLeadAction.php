<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Triggers\Actions\ApplyLeadClosingStatusAction;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;

/**
 * One row of VinSolutions' lead list (`/leads`, v3) into Kanvas, as the bulk download does it.
 * `$user` must be linked to a VinSolutions user of the company's dealer.
 */
class ImportLeadAction
{
    public function __construct(
        protected readonly Apps $app,
        protected readonly Companies $company,
        protected readonly Users $user,
    ) {
    }

    /**
     * @param array $row a list row: `leadId`, `leadType`, `createdUtc`
     * @param bool $startConversation new internet leads get a channel and the AI's first message
     * @param bool $markDownloaded every new lead is marked as downloaded from VinSolutions
     */
    public function execute(array $row, bool $startConversation, bool $markDownloaded = false): ImportOutcomeEnum
    {
        $vinLeadId = (int) ($row['leadId'] ?? 0);
        $leadType = (string) ($row['leadType'] ?? '');

        return Cache::lock("vinsolution_lead_sync:{$this->company->getId()}:{$vinLeadId}", 10)->block(
            10,
            function () use ($vinLeadId, $leadType, $row, $startConversation, $markDownloaded): ImportOutcomeEnum {
                $existing = Lead::getByCustomFieldTransactionSafe(
                    CustomFieldEnum::LEADS->value,
                    $vinLeadId,
                    $this->company
                );

                // Checked on the list row so a skipped lead costs no further VinSolutions calls.
                if ($existing === null && ConfigurationEnum::skipsCrmServiceLead($this->company, $leadType)) {
                    return ImportOutcomeEnum::SKIPPED;
                }

                $result = $this->pull($vinLeadId, skipUnimportedServiceLeads: $existing === null);

                if (empty($result)) {
                    return ImportOutcomeEnum::SKIPPED;
                }

                $lead = Lead::getById((int) $result[0]['id'], $this->app);
                $vinSolutionDateIn = (string) ($row['createdUtc'] ?? '');

                if ($existing === null && $markDownloaded) {
                    $this->markDownloaded($lead, $vinSolutionDateIn);
                }

                if ($existing === null && $startConversation && strtolower($leadType) === 'internet') {
                    $this->startConversation($lead, $vinSolutionDateIn);
                }

                new ApplyLeadClosingStatusAction($lead)->execute();

                return $existing === null ? ImportOutcomeEnum::CREATED : ImportOutcomeEnum::UPDATED;
            }
        );
    }

    protected function pull(int $vinLeadId, bool $skipUnimportedServiceLeads): array
    {
        return new PullLeadAction($this->app, $this->company, $this->user)->execute(
            leadId: $vinLeadId,
            skipUnimportedServiceLeads: $skipUnimportedServiceLeads
        );
    }

    private function markDownloaded(Lead $lead, string $vinSolutionDateIn): void
    {
        $lead->set('downloaded_from_vin_solution', true);
        $lead->set('vin_solution_date_in', $vinSolutionDateIn);
    }

    /**
     * With the company's `ai` on, the pull already started it on a fresh lead and set the channel.
     */
    private function startConversation(Lead $lead, string $vinSolutionDateIn): void
    {
        if ($lead->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value)) {
            return;
        }

        if (! $lead->get('downloaded_from_vin_solution')) {
            $this->markDownloaded($lead, $vinSolutionDateIn);
        }

        $hasEmail = $lead->people?->getEmails()->count() > 0;
        $hasCellPhone = $lead->people?->getCellPhones()->count() > 0;

        $channel = match (true) {
            $hasCellPhone => 'sms',
            $hasEmail => 'email',
            default => null,
        };

        if ($channel !== null) {
            new ChannelPreferenceService($lead)->suggestMedium($channel);
        }

        $lead->fireWorkflow(
            WorkflowEnum::FAKE_CONTEXT->value,
            true,
            [
                'app' => $lead->app,
            ]
        );
        $lead->set('lead_first_contacted_cli_at', Carbon::now()->toDateTimeString());
    }
}
