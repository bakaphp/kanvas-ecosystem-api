<?php

declare(strict_types=1);

namespace Kanvas\Companies\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;

/**
 * For models that mix the app's own rows (companies_id = 0) with each company's. The admin role is
 * app-wide, so only the app owner reads every company.
 */
trait HidesOtherCompanies
{
    public function scopeReadableByCurrentUser(Builder $query): Builder
    {
        $user = auth()->user();

        return $user->isOwnerOf(app(Apps::class))
            ? $query
            : $query->whereIn($this->qualifyColumn('companies_id'), [
                AppEnums::GLOBAL_COMPANY_ID->getValue(),
                $user->currentCompanyId(),
            ]);
    }
}
