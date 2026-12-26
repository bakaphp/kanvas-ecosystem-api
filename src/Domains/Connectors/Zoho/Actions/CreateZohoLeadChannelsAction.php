<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Zoho\Actions;

use Kanvas\Guild\Customers\Actions\CreateLeadSocialChannelsAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\CompanySalesAgentLocatorService;

/**
 * Opens the channels of a lead pulled from Zoho, owned by the company's SalesAssist agent or, when no
 * agent is one, its first agent. A company with no agent gets no channels.
 */
class CreateZohoLeadChannelsAction
{
    public function __construct(
        protected readonly Lead $lead,
        protected readonly array $params = [],
    ) {
    }

    public function execute(): void
    {
        $agent = $this->agent();

        if ($agent === null) {
            return;
        }

        new CreateLeadSocialChannelsAction(
            $this->lead,
            $this->lead->app,
            $this->params,
            $agent->getId(),
        )->execute();
    }

    protected function agent(): ?Agent
    {
        $app = $this->lead->app;
        $company = $this->lead->company;

        return new CompanySalesAgentLocatorService($app, $company)->conversationAgent()
            ?? Agent::fromApp($app->getId())->fromCompany($company->getId())->notDeleted()->first();
    }
}
