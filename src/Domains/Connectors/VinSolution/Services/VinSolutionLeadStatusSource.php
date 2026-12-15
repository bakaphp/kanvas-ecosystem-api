<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Kanvas\Connectors\VinSolution\Actions\PullLeadAction;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\SingleActiveLead\Contracts\LeadStatusSource;

/**
 * A pull overwrites the lead's status with VinSolutions' LeadStatusType, which is how a duplicate
 * VinSolutions closed on its side reaches Kanvas.
 */
final class VinSolutionLeadStatusSource implements LeadStatusSource
{
    public function manages(Lead $lead): bool
    {
        return ! empty($lead->get(CustomFieldEnum::LEADS->value))
            && ! empty($lead->company?->get(ConfigurationEnum::COMPANY->value));
    }

    public function refresh(Lead $lead): void
    {
        new PullLeadAction($lead->app, $lead->company, $lead->user)->execute($lead);
    }
}
