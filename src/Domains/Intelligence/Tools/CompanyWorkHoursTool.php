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
        return $this->hours->statusAt($this->now);
    }
}
