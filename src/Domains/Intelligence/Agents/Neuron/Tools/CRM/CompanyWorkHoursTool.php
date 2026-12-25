<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Carbon\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType as ToolsPropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Company Work Hours', category: 'crm', readOnly: true)]
class CompanyWorkHoursTool extends Tool
{
    use HasKanvasContext;

    protected string $name = 'get_company_work_hours';

    protected ?string $description = 'Get the current company work hours status (work_hours or after_hours), whether it opens later today (opens_later_today: after_hours before today\'s opening, not closed for the day), whether the company is closed for the whole of today (closed_today, with closed_reason: a date the company closed, a holiday, or a day off its schedule; treat it as after_hours all day and do not offer a visit, a call or an appointment for today), schedule, current time based on company timezone, company timezone, and next open time.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'companies_id',
                type: ToolsPropertyType::INTEGER,
                description: 'The ID of the company to check work hours for.',
                required: true,
            ),
        ];
    }

    public function __invoke(int $companies_id): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('work hours');
        }

        $refusal = $this->narrowReadScope($companies_id);

        if ($refusal !== null) {
            return $refusal;
        }

        $hours = new BusinessHours(Companies::getById($companies_id));

        return [
            ...$hours->statusAt(Carbon::now()),
            'company_timezone' => $hours->timezone(),
        ];
    }
}
