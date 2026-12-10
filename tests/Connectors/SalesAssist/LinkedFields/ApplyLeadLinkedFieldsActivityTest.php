<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\SalesAssist\Activities\ApplyLeadLinkedFieldsActivity;
use Kanvas\Connectors\SalesAssist\LinkedFields\Actions\SaveLeadLinkedFieldsAction;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Models\StoredWorkflow;
use Spatie\Activitylog\Models\Activity;
use Tests\Connectors\SalesAssist\LinkedFields\Concerns\BuildsLinkedFieldsLead;
use Tests\TestCase;

final class ApplyLeadLinkedFieldsActivityTest extends TestCase
{
    use BuildsLinkedFieldsLead;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm'];

    public function testSavingThePdfEditorUpdatesThePersonAndTheLinkedFields(): void
    {
        $lead = $this->makeLead();
        $lead->withoutWorkflows(fn () => $lead->set(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value, [
            'contact.name' => 'Ana Maria Diaz',
            'contact.email' => 'ana.maria@example.com',
            'lead.trade-in.tag_number' => 'TAG1',
        ]));

        $result = $this->runActivity($lead);

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame('Ana Maria Diaz', $lead->people->refresh()->name);

        $saved = Activity::query()
            ->where('subject_type', Lead::class)
            ->where('subject_id', $lead->getId())
            ->where('log_name', SaveLeadLinkedFieldsAction::LOG_NAME)
            ->firstOrFail()
            ->properties
            ->toArray();

        $this->assertSame('Ana Maria Diaz', $saved['contact.name']);
        $this->assertSame('ana.maria@example.com', $saved['contact.email']);
        $this->assertSame('TAG1', $saved['lead.trade-in.tag_number']);
    }

    public function testALeadWithoutPdfEditorFieldsIsSkipped(): void
    {
        $result = $this->runActivity($this->makeLead());

        $this->assertTrue($result['skipped'] ?? false);
    }

    private function runActivity(Lead $lead): array
    {
        $activity = new ApplyLeadLinkedFieldsActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        );

        return $activity->execute($lead, app(Apps::class), []);
    }
}
