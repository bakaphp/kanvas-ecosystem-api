<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Tools;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\BusinessHours;
use Kanvas\Intelligence\Contracts\ContextToolInterface;
use Override;

class CompanyWorkHoursTool implements ContextToolInterface
{
    protected Carbon $now;
    protected BusinessHours $hours;

    /**
     * Accepts either a Companies row directly, or any Eloquent model with a
     * `->company` relation (Lead, Deal, etc.). The follow-up dispatcher calls
     * with Companies; legacy agent-tool callers pass entities-with-company.
     */
    public function __construct(
        protected Model $entity
    ) {
        $company = $this->entity instanceof Companies
            ? $this->entity
            : $this->entity->company;

        $this->hours = new BusinessHours($company);
        $this->now = Carbon::now($this->hours->timezone());
    }

    #[Override]
    public function execute(array $params = []): array
    {
        [$opensAt, $closesAt] = $this->hours->openCloseOn($this->now);
        $nextOpen = $this->hours->nextOpenAfter($this->now);

        return [
            'status' => $this->hours->isOpenAt($this->now) ? 'work_hours' : 'after_hours',
            'weekday' => $this->now->englishDayOfWeek,
            'opens_at_local' => $opensAt?->format('H:i') ?? '',
            'closes_at_local' => $closesAt?->format('H:i') ?? '',
            'next_open_iso' => $nextOpen->toIso8601String(),
            'next_open_human' => $nextOpen->format('l jS \\a\\t h:i A'),
            'current_time' => $this->now->format('Y-m-d H:i:s'),
        ];
    }
}
