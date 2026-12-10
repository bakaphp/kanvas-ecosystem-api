<?php

declare(strict_types=1);

namespace Tests\Connectors\SalesAssist\LinkedFields;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Elead\Handlers\ELeadHandler;
use Kanvas\Connectors\SalesAssist\Activities\ApplyLeadLinkedFieldsActivity;
use Kanvas\Connectors\SalesAssist\Concerns\DeclaresSalesAssistPullRules;
use Kanvas\Connectors\VinSolution\Handlers\VinSolutionHandler;
use Kanvas\Connectors\VinSolution\Workflow\PushLinkedFieldsVehiclesActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\Models\Rule;
use Kanvas\Workflow\Rules\Models\RuleCondition;
use Kanvas\Workflow\Rules\Models\RuleType;
use Tests\TestCase;
use Workflow\WorkflowStub;

/**
 * The frontend saves the PDF editor with the generic custom-field mutation, so the only thing telling
 * these rules apart from every other custom field saved on a lead is the field name the event carries.
 */
final class PdfEditorRuleTest extends TestCase
{
    use DatabaseTransactions;

    public function testSavingACustomFieldTellsTheWorkflowWhichFieldItWas(): void
    {
        $lead = new class () extends Lead {
            public array $fired = [];

            public function fireWorkflow(string $event, bool $async = true, array $params = []): ?WorkflowStub
            {
                $this->fired[] = [$event, $params];

                return null;
            }
        };
        $lead->forceFill(Lead::factory()->make()->getAttributes())->save();

        $lead->set(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value, ['contact.name' => 'Ana']);

        $this->assertContains(
            [
                WorkflowEnum::CREATE_CUSTOM_FIELD->value,
                [Lead::CUSTOM_FIELD_NAME_PARAM => ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value],
            ],
            $lead->fired
        );
    }

    public function testTheRuleMatchesOnlyThePdfEditorField(): void
    {
        $condition = DeclaresSalesAssistPullRules::pdfEditorSaved();
        $rule = Rule::factory()->create([
            'rules_types_id' => RuleType::firstOrCreate(['name' => WorkflowEnum::CREATE_CUSTOM_FIELD->value])->getId(),
        ]);
        RuleCondition::factory()->create([
            'rules_id' => $rule->getId(),
            'attribute_name' => $condition->attribute_name,
            'operator' => $condition->operator->value,
            'value' => $condition->value,
        ]);
        $lead = Lead::factory()->make();

        $this->assertTrue($rule->matches($lead, [Lead::CUSTOM_FIELD_NAME_PARAM => 'actions_pdf_custom_form']));
        $this->assertFalse($rule->matches($lead, [Lead::CUSTOM_FIELD_NAME_PARAM => 'prefill-sign-docs']));
        $this->assertFalse($rule->matches($lead, []));
    }

    public function testEveryDealerCrmAppliesTheEditorAndOnlyVinSolutionsPushesTheVehicles(): void
    {
        $company = auth()->user()->getCurrentCompany();
        $vinSolution = $this->activities(new VinSolutionHandler(app(Apps::class), $company, new Regions(), []));
        $eLead = $this->activities(new ELeadHandler(app(Apps::class), $company, new Regions(), []));

        $this->assertContains(ApplyLeadLinkedFieldsActivity::class, $vinSolution);
        $this->assertContains(PushLinkedFieldsVehiclesActivity::class, $vinSolution);
        $this->assertContains(ApplyLeadLinkedFieldsActivity::class, $eLead);
        $this->assertNotContains(PushLinkedFieldsVehiclesActivity::class, $eLead);
    }

    /**
     * @return list<class-string>
     */
    private function activities(VinSolutionHandler|ELeadHandler $handler): array
    {
        return array_map(
            fn ($rule): string => $rule->activity,
            array_values(array_filter(
                $handler->defaultRules(),
                fn ($rule): bool => $rule->trigger === WorkflowEnum::CREATE_CUSTOM_FIELD
            ))
        );
    }
}
