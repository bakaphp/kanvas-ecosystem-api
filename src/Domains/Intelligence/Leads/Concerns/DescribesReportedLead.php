<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Leads\Concerns;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Leads\Models\Lead;

trait DescribesReportedLead
{
    private function leadName(Lead $lead): string
    {
        return $lead->people?->name ?: trim($lead->firstname . ' ' . $lead->lastname);
    }

    private function onDealersClock(Lead $lead, ?Carbon $at): string
    {
        return $at?->copy()->setTimezone($lead->company->getTimezoneOrUtc())->format('m-d H:i') ?? '-';
    }
}
