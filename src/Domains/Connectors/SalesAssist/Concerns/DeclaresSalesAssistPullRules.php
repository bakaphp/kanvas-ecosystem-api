<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Concerns;

use Baka\Contracts\DefaultRule;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Connectors\SalesAssist\Activities\ApplyLeadLinkedFieldsActivity;
use Kanvas\Connectors\SalesAssist\Activities\PullLeadActivity;
use Kanvas\Connectors\SalesAssist\Activities\PullPeopleActivity;
use Kanvas\Connectors\SalesAssist\Activities\RecordAgentReachOutActivity;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\DataTransferObject\RuleConditionData;
use Kanvas\Workflow\Rules\Enums\RuleConditionOperatorEnum;

/**
 * Every dealer CRM answers a pull through the SalesAssist dispatcher, which picks the vendor from
 * the company's own configuration — so all of them declare the same two rules, plus the one that
 * shows an agent's reach-out on the lead's legacy SalesAssist channels and the one that applies what
 * staff save in the e-sign PDF editor.
 */
trait DeclaresSalesAssistPullRules
{
    public function defaultRules(): array
    {
        return [
            new DefaultRule(
                trigger: WorkflowEnum::PULL,
                model: Lead::class,
                activity: PullLeadActivity::class,
                name: 'SalesAssist pull lead from CRM',
            ),
            new DefaultRule(
                trigger: WorkflowEnum::PULL,
                model: People::class,
                activity: PullPeopleActivity::class,
                name: 'SalesAssist pull people from CRM',
            ),
            new DefaultRule(
                trigger: WorkflowEnum::AGENT_REACHED_OUT,
                model: Lead::class,
                activity: RecordAgentReachOutActivity::class,
                name: 'SalesAssist record the agent reach-out',
                isAsync: true,
            ),
            new DefaultRule(
                trigger: WorkflowEnum::CREATE_CUSTOM_FIELD,
                model: Lead::class,
                activity: ApplyLeadLinkedFieldsActivity::class,
                name: 'SalesAssist apply the PDF editor fields',
                isAsync: true,
                conditions: [self::pdfEditorSaved()],
            ),
        ];
    }

    public static function pdfEditorSaved(): RuleConditionData
    {
        return new RuleConditionData(
            attribute_name: Lead::CUSTOM_FIELD_NAME_PARAM,
            operator: RuleConditionOperatorEnum::EQUAL,
            value: ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value,
        );
    }
}
