<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Reports\Repositories\Concerns;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Collection;
use Kanvas\Scribe\Ledger\Models\Account;

trait LoadsChartAccounts
{
    /**
     * @return Collection<int, Account>
     */
    private function loadActiveAccounts(AppInterface $app, CompanyInterface $company): Collection
    {
        return Account::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->orderBy('account_number')
            ->get();
    }
}
