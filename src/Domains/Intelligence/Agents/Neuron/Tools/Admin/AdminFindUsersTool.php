<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Admin;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\MatchesNameTerms;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Override;

#[AgentTool(name: 'Admin Find Users', category: 'ecosystem', readOnly: true)]
class AdminFindUsersTool extends AdminSearchTool
{
    use MatchesNameTerms;

    /** An app owner belongs to every company of the app. */
    private const int MAX_COMPANIES_LISTED = 10;

    protected string $name = 'admin_find_users';

    protected ?string $description = 'Find user accounts across the WHOLE app, in every company, by name, '
        . 'email or phone. Only works for an owner of the app. For teammates of your own company use '
        . 'find_teammate instead. A name or email matches partially; a phone must be complete. Returns '
        . 'user_id, name, email, phones, companies_count and up to 10 of the companies each user belongs '
        . 'to. truncated: true means there are more matches: ask for a more specific search.';

    #[Override]
    protected function resultKey(): string
    {
        return 'users';
    }

    #[Override]
    protected function search(string $query): Builder
    {
        $users = Users::query()
            ->select([
                'id',
                'firstname',
                'lastname',
                'displayname',
                'email',
                'cell_phone_number',
                'phone_number',
            ])
            ->notDeleted()
            ->whereIn('id', $this->memberships()->select('users_id'))
            ->orderBy('id');

        $matchBy = PeopleMatchByEnum::detect($query);

        if ($matchBy !== PeopleMatchByEnum::PHONE) {
            return $this->scopeToNameMatch($users, ['firstname', 'lastname', 'displayname', 'email'], $query);
        }

        return $users->where(function (Builder $phones) use ($matchBy, $query): void {
            foreach (['cell_phone_number', 'phone_number'] as $column) {
                $phones->orWhere(DB::raw($matchBy->storedValueSql($column)), $matchBy->normalize($query));
            }
        });
    }

    #[Override]
    protected function present(Collection $records): array
    {
        $companies = $this->memberships()
            ->where('companies_id', '!=', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->whereIn('users_id', $records->modelKeys())
            ->orderBy('companies_id')
            ->get(['users_id', 'companies_id'])
            ->groupBy('users_id');

        $listed = $companies->map(
            fn (Collection $memberships): Collection => $memberships->take(self::MAX_COMPANIES_LISTED)
        );
        new Collection($listed->flatten()->all())->load('company');

        return $records->map(fn (Users $user): array => [
            'user_id' => $user->getId(),
            'name' => $user->fullName(),
            'displayname' => $user->displayname,
            'email' => $user->email,
            'cell_phone' => Str::trimToNull($user->cell_phone_number),
            'phone' => Str::trimToNull($user->phone_number),
            'companies_count' => $companies->get($user->getId())?->count() ?? 0,
            'companies' => $listed->get($user->getId())
                ?->map($this->tenantCompanyOf(...))
                ->values()
                ->all() ?? [],
        ])->all();
    }

    /**
     * @return Builder<UsersAssociatedApps>
     */
    private function memberships(): Builder
    {
        return UsersAssociatedApps::query()->fromApp($this->app)->notDeleted();
    }
}
