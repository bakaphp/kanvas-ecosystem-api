<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Activities\GenerateLeadLinkedFieldActivity;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\SaveLeadLinkedFieldsAction;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum as VinSolutionCustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Models\StoredWorkflow;
use Spatie\Activitylog\Models\Activity;
use Tests\Connectors\SalesAssist\LinkedFields\Concerns\BuildsLinkedFieldsLead;
use Tests\Connectors\Traits\RegistersInternalIntegration;
use Tests\TestCase;

final class GenerateLeadLinkedFieldActivityTest extends TestCase
{
    use BuildsLinkedFieldsLead;
    use DatabaseTransactions;
    use RegistersInternalIntegration;

    protected $connectionsToTransact = [null, 'crm', 'workflow', 'ecosystem'];

    public function testTheFieldsAreBuiltHereAndSavedOnTheLeadsLog(): void
    {
        Http::fake();
        $this->registerInternalIntegration();
        $lead = $this->makeLead();

        $result = $this->runActivity($lead);

        Http::assertNothingSent();
        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame('Ana Diaz', $this->savedFields($lead)['contact.name']);
    }

    public function testASecondRunUpdatesTheSameRowAndKeepsValuesTheLeadNoLongerHas(): void
    {
        $this->registerInternalIntegration();
        $lead = $this->makeLead();
        $lead->set('actions_pdf_custom_form', ['contact.address.po_box' => 'PO 12']);

        $this->runActivity($lead);
        $lead->del('actions_pdf_custom_form');
        $lead->people->update(['name' => 'Ana Maria Diaz']);
        $this->runActivity($lead->refresh());

        $fields = $this->savedFields($lead);
        $this->assertSame(1, $this->logRows($lead)->count());
        $this->assertSame('Ana Maria Diaz', $fields['contact.name']);
        $this->assertSame('PO 12', $fields['contact.address.po_box']);
    }

    public function testABdAgentRemovedInTheCrmIsClearedFromTheSavedFields(): void
    {
        $this->registerInternalIntegration();
        $lead = $this->makeLead();
        $lead->set(VinSolutionCustomFieldEnum::LEAD_BD_AGENT->value, 'Bea Agent');
        $this->runActivity($lead);
        $this->assertSame('Bea Agent', $this->savedFields($lead)['lead.bd-agent']);

        $lead->set(VinSolutionCustomFieldEnum::LEAD_BD_AGENT->value, '');
        $this->runActivity($lead->refresh());
        $this->assertSame('', $this->savedFields($lead)['lead.bd-agent']);
    }

    private function runActivity(Lead $lead): array
    {
        $activity = new GenerateLeadLinkedFieldActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );

        return $activity->execute($lead, app(Apps::class), []);
    }

    private function logRows(Lead $lead): Builder
    {
        return Activity::query()
            ->where('subject_type', Lead::class)
            ->where('subject_id', $lead->getId())
            ->where('log_name', SaveLeadLinkedFieldsAction::LOG_NAME);
    }

    private function savedFields(Lead $lead): array
    {
        return $this->logRows($lead)->latest()->firstOrFail()->properties->toArray();
    }
}
