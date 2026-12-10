<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Reynolds\Actions;

use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\Connectors\Reynolds\Client;
use Kanvas\Connectors\Reynolds\DataTransferObject\Lead as LeadData;
use Kanvas\Connectors\Reynolds\Enums\ConfigurationEnum;
use Kanvas\Connectors\Reynolds\Enums\CustomFieldEnum;
use Kanvas\Connectors\Reynolds\Enums\TransactionCodeEnum;
use Kanvas\Connectors\Reynolds\Exceptions\LeadPredatesReynoldsException;
use Kanvas\Connectors\Reynolds\Services\ApplicationAreaBuilder;
use Kanvas\Guild\Leads\Models\Lead as LeadModel;

class PushLeadAction
{
    private const ROOT_ELEMENT = 'rey_SalesAssistCRMInsertSalesLead';

    public function __construct(
        protected LeadModel $lead
    ) {
    }

    public function execute(): array
    {
        // Upsert semantics: if the lead already carries a REYNOLDS_PROSPECT_ID
        // it exists in R&R and can only be Updated (USL) — re-sending an ISL
        // for the same prospect makes R&R reject the request.
        if ($this->lead->get(CustomFieldEnum::PROSPECT_ID->value)) {
            return new UpdateLeadAction($this->lead)->execute();
        }

        // A lead older than the company's Reynolds connection came from the CRM it used before, and a
        // dealer moving to Focus brings those deals along: inserting it again duplicates the deal under
        // today's date. The extension's prospect sync links it instead, when its prospect is still open.
        if ($this->predatesReynolds()) {
            throw new LeadPredatesReynoldsException(
                "Lead {$this->lead->getId()} predates the company's Reynolds connection; not inserted as a new prospect"
            );
        }

        $client = new Client($this->lead->app, $this->lead->company);
        $payload = $this->buildPayload($client);

        $response = $client->processMessage(self::ROOT_ELEMENT, $payload);

        // R&R can return <ProspectId/> (empty self-closing) which the XML parser
        // resolves to an empty array rather than null. Normalize to ?string.
        $prospectIdRaw = $response['TransStatus']['ProspectId'] ?? null;
        $prospectId = is_scalar($prospectIdRaw) ? (string) $prospectIdRaw : null;

        if ($prospectId !== null) {
            $this->lead->people->set(CustomFieldEnum::NAME_REC_ID->value, $prospectId);
            $this->lead->set(CustomFieldEnum::PROSPECT_ID->value, $prospectId);
        }

        return [
            'prospect_id' => $prospectId,
            'response' => $response,
        ];
    }

    /**
     * The dealer-number setting's `created_at` is when the company connected Reynolds: settings are
     * upserted, and a re-save rewrites only the value and `updated_at`.
     */
    private function predatesReynolds(): bool
    {
        $connectedAt = CompaniesSettings::query()
            ->where('companies_id', $this->lead->companies_id)
            ->where('name', ConfigurationEnum::REYNOLDS_DEALER_NUMBER->value)
            ->value('created_at');

        return $connectedAt !== null && $this->lead->created_at->lt(Carbon::parse($connectedAt));
    }

    private function buildPayload(Client $client): array
    {
        $leadData = LeadData::fromLead($this->lead);
        $peopleSection = new SyncPeopleAction($this->lead->people)->execute();

        // DesiredVehicle and PotentialTrade are intentionally not pushed back to
        // Reynolds — see LeadDTO docblock. Pull keeps the inbound data on the
        // lead as custom fields but we never send it up.
        $record = array_filter([
            'Prospect' => $leadData->toProspect(),
        ], fn ($v) => ! empty($v));

        $record += $peopleSection;

        return [
            'ApplicationArea' => ApplicationAreaBuilder::build(
                $client,
                TransactionCodeEnum::INSERT_SALES_LEAD,
                'I'
            ),
            'Record' => $record,
        ];
    }
}
