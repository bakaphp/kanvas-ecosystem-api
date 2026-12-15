<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead;

use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;

final readonly class CurrentLead
{
    /**
     * @param Collection<int, Lead> $held open leads waiting behind the current one, newest first
     */
    public function __construct(
        public ?Lead $lead,
        public LeadContextEnum $context,
        public Collection $held,
    ) {
    }
}
