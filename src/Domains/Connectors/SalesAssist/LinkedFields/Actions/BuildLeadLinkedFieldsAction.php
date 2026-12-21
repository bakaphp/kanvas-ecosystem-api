<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Actions;

use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\ContactFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\DealFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\InsuranceFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\LeadFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\PayoffFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\RooftopFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\TradeInFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\ValidIdFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\Fields\VehicleFields;
use Kanvas\Connectors\SalesAssist\LinkedFields\LinkedFieldsSource;
use Kanvas\Connectors\SalesAssist\LinkedFields\PrefillOverlay;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * The values the e-sign PDFs prefill from, keyed by the PDF's field names. Built from the lead, its
 * person, its submitted forms and the CRM data already pulled onto it; no CRM is called.
 *
 * A field the PDF has but only staff fill (borrowed vehicle, leasing company, we-owe lines…) is not
 * listed: the prefill overlay copies every key staff saved.
 */
class BuildLeadLinkedFieldsAction
{
    public function __construct(
        private readonly Lead $lead,
    ) {
    }

    public function execute(): array
    {
        $source = new LinkedFieldsSource($this->lead);
        $tradeIn = new TradeInFields($source);

        return new PrefillOverlay($source)->apply([
            ...new RooftopFields($source)->fields(),
            ...new ContactFields($source)->fields(),
            ...new LeadFields($source)->fields(),
            ...new VehicleFields($source)->fields(),
            ...$tradeIn->fields(),
            ...new PayoffFields($source)->fields(),
            ...new InsuranceFields($source)->fields(),
            ...new ValidIdFields($source)->fields(),
            ...new DealFields($source, $tradeIn->tradeIn()['pay_off'])->fields(),
        ]);
    }
}
