<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Zoho\Jobs;

use Baka\Support\Str;
use Baka\Traits\ScalarCoercionTrait;
use Kanvas\Connectors\Zoho\Client;
use Kanvas\Connectors\Zoho\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Override;

#[WorkflowAction(
    name: 'Zoho Deal Updates Lead Status',
    description: 'Receiver that moves a Kanvas lead\'s status when its Zoho deal changes, so the pipeline '
        . 'reflects what sales did in Zoho, and keeps the deal\'s amount and closing date on the lead. '
        . 'Inbound one-way.',
    integration: IntegrationsEnum::ZOHO,
)]
class UpdateLeadFromZohoDealWebhookJob extends ProcessWebhookJob
{
    use ScalarCoercionTrait;

    /**
     * Lead field => the Zoho deal field appended to it.
     */
    private const array DEAL_NOTE_FIELDS = [
        'description' => 'Description',
        'agent_notes' => 'Agent_Notes',
        'uw_notes' => 'Underwriter_Notes1',
    ];

    #[Override]
    public function execute(): array
    {
        $zohoDealId = $this->webhookRequest->payload['DealID'] ?? null;

        if ($zohoDealId === null) {
            return [
                'message' => 'Zoho Deal ID not found',
            ];
        }

        $zohoDealInfo = $this->fetchDeal((string) $zohoDealId);

        if (empty($zohoDealInfo)) {
            return [
                'message' => 'Zoho Deal not found',
                'zoho_data' => $zohoDealInfo,
            ];
        }

        $leadId = $zohoDealInfo['ZCRM_Lead_ID'] ?? null;
        $dealStage = $zohoDealInfo['Stage'] ?? null;

        if ($leadId === null) {
            return [
                'message' => 'Zoho Deal SubID not found',
                'zoho_data' => $zohoDealInfo,
            ];
        }

        /**
         * @todo  make this dynamic to find the lead by other custom fields
         */
        $lead = Lead::getByCustomFieldTransactionSafe(
            CustomFieldEnum::ZOHO_LEAD_ID->value,
            (string) $leadId,
            $this->receiver->company
        );

        if (! $lead) {
            return [
                'message' => 'Lead not found for Zoho Lead ID',
                'zoho_data' => $zohoDealInfo,
            ];
        }

        if ($lead->company->getId() !== $this->receiver->company->getId() || $lead->app->getId() !== $this->receiver->app->getId()) {
            return [
                'message' => 'Lead company does not match receiver company',
                'zoho_data' => $zohoDealInfo,
            ];
        }

        $this->appendDealNotes($lead, $zohoDealInfo);
        $this->syncDealOutcome($lead, $zohoDealInfo);

        $leadStatus = LeadStatus::firstOrCreate(
            [
                'name' => $dealStage,
            ],
            [
                'is_default' => 0,
            ]
        );

        $lead->leads_status_id = $leadStatus->id;
        $lead->saveOrFail();

        return [
            'message' => 'Zoho Lead updated from Deal webhook successfully',
            'zoho_info' => $zohoDealInfo,
            'lead_id' => $lead->id,
            'lead' => $lead->toArray(),
        ];
    }

    protected function fetchDeal(string $zohoDealId): array
    {
        return Client::getInstance($this->receiver->app, $this->receiver->company)
            ->deals
            ->get($zohoDealId)
            ->getData();
    }

    /**
     * The lead keeps what it had (a form's answers, a rep's notes) and the deal's note goes below it.
     * Zoho calls on every stage or note change, so the note last appended is remembered: the same note
     * is not added twice, and an edited one replaces its earlier copy while that copy is still last.
     * An empty deal note changes nothing.
     */
    protected function appendDealNotes(Lead $lead, array $zohoDealInfo): void
    {
        $appended = $lead->get(CustomFieldEnum::ZOHO_DEAL_APPENDED_NOTES->value);
        $appended = is_array($appended) ? $appended : [];
        $before = $appended;

        foreach (self::DEAL_NOTE_FIELDS as $leadField => $zohoField) {
            $dealNote = self::nullableText($zohoDealInfo[$zohoField] ?? null);
            $previous = $appended[$leadField] ?? null;

            if ($dealNote === null || $dealNote === $previous) {
                continue;
            }

            $current = $this->readNote($lead, $leadField);
            $merged = $this->mergeNote($current, $previous, $dealNote);

            if ($merged !== $current) {
                $this->writeNote($lead, $leadField, $merged);
            }

            $appended[$leadField] = $dealNote;
        }

        if ($appended !== $before) {
            $lead->set(CustomFieldEnum::ZOHO_DEAL_APPENDED_NOTES->value, $appended);
        }
    }

    private function mergeNote(?string $current, ?string $previous, string $dealNote): string
    {
        if ($current === null) {
            return $dealNote;
        }

        if ($previous !== null && str_ends_with($current, $previous)) {
            $current = Str::trimToNull(substr($current, 0, -strlen($previous)));

            return $current === null ? $dealNote : $current . "\n\n" . $dealNote;
        }

        return str_contains($current, $dealNote) ? $current : $current . "\n\n" . $dealNote;
    }

    private function readNote(Lead $lead, string $leadField): ?string
    {
        return self::nullableText($leadField === 'description' ? $lead->description : $lead->get($leadField));
    }

    private function writeNote(Lead $lead, string $leadField, string $note): void
    {
        if ($leadField === 'description') {
            $lead->description = $note;

            return;
        }

        $lead->set($leadField, $note);
    }

    /**
     * Each set() is a Redis write, a DB upsert and a workflow event, so a deal that never had an amount
     * or date writes nothing.
     */
    protected function syncDealOutcome(Lead $lead, array $zohoDealInfo): void
    {
        $outcome = [
            CustomFieldEnum::ZOHO_DEAL_AMOUNT->value => $zohoDealInfo['Amount'] ?? null,
            CustomFieldEnum::ZOHO_DEAL_CLOSING_DATE->value => $zohoDealInfo['Closing_Date'] ?? null,
        ];

        foreach ($outcome as $key => $value) {
            if ($value !== null || $lead->get($key) !== null) {
                $lead->set($key, $value);
            }
        }
    }
}
