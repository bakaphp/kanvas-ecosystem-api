<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Support;

use Baka\Contracts\AppInterface;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;

/**
 * Marks contact search results that are a teammate: `team_member: true` when one of the contact's
 * emails or phones belongs to an active member of the contact's own company in the app. Nothing is
 * added otherwise, to keep the results small. Make one per search: each company's members are
 * loaded once, the first time one of its contacts is checked.
 */
final class TeamMemberFlags
{
    /**
     * @var array<int, CompanyTeam|null>
     */
    private array $teams = [];

    public function __construct(
        private readonly AppInterface $app,
    ) {
    }

    /**
     * @return array{team_member?: true}
     */
    public function for(People $person): array
    {
        return $this->teamOf((int) $person->companies_id)?->hasContactOf($person) === true
            ? ['team_member' => true]
            : [];
    }

    private function teamOf(int $companyId): ?CompanyTeam
    {
        if (! array_key_exists($companyId, $this->teams)) {
            $company = Companies::query()->notDeleted()->find($companyId);
            $this->teams[$companyId] = $company instanceof Companies
                ? new CompanyTeam($this->app, $company)
                : null;
        }

        return $this->teams[$companyId];
    }
}
