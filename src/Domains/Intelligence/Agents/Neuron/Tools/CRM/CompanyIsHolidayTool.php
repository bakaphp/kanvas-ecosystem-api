<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Kanvas\Companies\Services\CompanyHolidayService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesLeadForTool;
use NeuronAI\Tools\PropertyType as ToolsPropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Company Is Holiday', category: 'crm', readOnly: true)]
class CompanyIsHolidayTool extends Tool
{
    use ResolvesLeadForTool;

    protected string $name = 'check_company_holiday';

    protected ?string $description = 'Check if today is a holiday, whether the company opens today (is_a_working_day: its schedule on an ordinary day, whether it stays open on a holiday; false all day on a date the company closed, is_closed_date with closed_date_reason, even when it is not a holiday), and whether the company recognizes the holiday for the AI to acknowledge.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'lead_id',
                type: ToolsPropertyType::INTEGER,
                description: 'The ID of the lead provided in the conversation context.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $lead_id): array
    {
        $result = $this->resolveLeadOrError($lead_id);
        if (is_array($result)) {
            return $result;
        }

        return new CompanyHolidayService($result->company)->check();
    }
}
