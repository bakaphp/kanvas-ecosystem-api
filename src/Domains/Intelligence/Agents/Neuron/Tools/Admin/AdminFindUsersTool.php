<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Admin;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Kanvas\Companies\Models\Companies;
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
        // An owner can change the email a user has in this app only, which leaves `users.email` behind.
        $email = "COALESCE(NULLIF(profile.email, ''), users.email)";
        $users = Users::query()
            ->leftJoin('users_associated_apps as profile', fn (JoinClause $join): JoinClause => $join
                ->on('profile.users_id', '=', 'users.id')
                ->where('profile.apps_id', $this->app->getId())
                ->where('profile.companies_id', AppEnums::GLOBAL_COMPANY_ID->getValue()))
            ->select([
                'users.id',
                'users.firstname',
                'users.lastname',
                'users.displayname',
                'users.cell_phone_number',
                'users.phone_number',
                DB::raw("{$email} as email"),
            ])
            ->notDeleted()
            ->whereIn('users.id', $this->memberships()->select('users_id'))
            ->orderBy('users.id');

        $matchBy = PeopleMatchByEnum::detect($query);

        if ($matchBy !== PeopleMatchByEnum::PHONE) {
            return $this->scopeToNameMatch(
                $users,
                ['users.firstname', 'users.lastname', 'users.displayname', DB::raw($email)],
                $query,
            );
        }

        return $users->where(function (Builder $phones) use ($matchBy, $query): void {
            foreach (['users.cell_phone_number', 'users.phone_number'] as $column) {
                $phones->orWhere(DB::raw($matchBy->storedValueSql($column)), $matchBy->normalize($query));
            }
        });
    }

    #[Override]
    protected function present(Collection $records): array
    {
        // Plain rows: an owner's memberships are every company of the app.
        $companyIds = $this->memberships()
            ->where('companies_id', '!=', AppEnums::GLOBAL_COMPANY_ID->getValue())
            ->whereIn('users_id', $records->modelKeys())
            ->orderBy('companies_id')
            ->toBase()
            ->get(['users_id', 'companies_id'])
            ->groupBy('users_id')
            ->map(fn (SupportCollection $rows): SupportCollection => $rows->pluck('companies_id'));

        $listed = $companyIds->map(
            fn (SupportCollection $ids): SupportCollection => $ids->take(self::MAX_COMPANIES_LISTED)
        );
        $names = Companies::query()->whereIn('id', $listed->flatten()->unique())->pluck('name', 'id');

        return $records->map(fn (Users $user): array => [
            'user_id' => $user->getId(),
            'name' => $user->fullName(),
            'displayname' => $user->displayname,
            'email' => $user->email,
            'cell_phone' => Str::trimToNull($user->cell_phone_number),
            'phone' => Str::trimToNull($user->phone_number),
            'companies_count' => $companyIds->get($user->getId())?->count() ?? 0,
            'companies' => $listed->get($user->getId())
                ?->map(fn (int $id): array => $this->tenantCompany($id, $names->get($id)))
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
