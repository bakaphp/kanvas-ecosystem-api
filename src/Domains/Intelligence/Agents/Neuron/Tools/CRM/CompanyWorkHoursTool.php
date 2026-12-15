<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Carbon\Carbon;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use NeuronAI\Tools\PropertyType as ToolsPropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

#[AgentTool(name: 'Company Work Hours', category: 'crm', readOnly: true)]
class CompanyWorkHoursTool extends Tool
{
    protected string $name = 'get_company_work_hours';

    protected ?string $description = 'Get the current company work hours status (work_hours or after_hours), schedule, current time based on company timezone, company timezone, and next open time.';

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
        $company = Companies::getById($companies_id);
        $hours = new BusinessHours($company);
        $now = Carbon::now($hours->timezone());

        [$opensAt, $closesAt] = $hours->openCloseOn($now);
        $nextOpen = $hours->nextOpenAfter($now);

        return [
            'status' => $hours->isOpenAt($now) ? 'work_hours' : 'after_hours',
            'weekday' => $now->dayName,
            'opens_at_local' => $opensAt?->format('H:i') ?? '',
            'closes_at_local' => $closesAt?->format('H:i') ?? '',
            'next_open_iso' => $nextOpen->toIso8601String(),
            'next_open_human' => $nextOpen->format('l jS \\a\\t h:i A'),
            'current_time' => $now->format('Y-m-d H:i:s'),
            'company_timezone' => $company->timezone,
        ];
    }
}
