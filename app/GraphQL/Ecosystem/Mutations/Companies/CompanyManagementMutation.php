<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Companies;

use App\GraphQL\Concerns\SyncsEntityRelatedInput;
use App\GraphQL\Ecosystem\Concerns\ProtectsSettings;
use Exception;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Actions\CreateCompaniesAction;
use Kanvas\Companies\Actions\DeactivateUserAction;
use Kanvas\Companies\Actions\UpdateCompaniesAction;
use Kanvas\Companies\DataTransferObject\Company;
use Kanvas\Companies\Jobs\DeleteCompanyJob;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesAddress;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Filesystem\Traits\HasMutationUploadFiles;
use Kanvas\Services\SetupService;
use Kanvas\Users\Actions\AddAdminsToCompanyAction;
use Kanvas\Users\Actions\AddUserCompanyAction;
use Kanvas\Users\Actions\ReassignDefaultCompanyAction;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Kanvas\Users\Models\UsersAssociatedCompanies;
use Kanvas\Users\Repositories\UsersRepository;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class CompanyManagementMutation
{
    use HasMutationUploadFiles;
    use ProtectsSettings;
    use SyncsEntityRelatedInput;

    /**
     * createCompany
     */
    public function createCompany(mixed $root, array $request): Companies
    {
        if (! auth()->user()->isAdmin()) {
            throw new AuthorizationException('Only admin can create companies, please contact your admin');
        }

        if (auth()->user()->isAdmin() && key_exists('users_id', $request['input'])) {
            $user = Users::getById($request['input']['users_id']);
            UsersRepository::belongsToThisApp($user, app(Apps::class)) ;
        } else {
            $user = auth()->user();
        }
        $dto = Company::viaRequest($request['input'], $user);
        $company = (new CreateCompaniesAction($dto))->execute();
        $branch = app(CompaniesBranches::class);
        $authUser = auth()->user();
        $app = app(Apps::class);

        new SetupService()->onBoarding(
            $user,
            app(Apps::class),
            $company
        );

        new AddAdminsToCompanyAction($app, $authUser, $company, $branch)->execute();

        self::syncTags(
            $company,
            $request['input'],
            $app,
            $authUser,
            $company
        );

        return $company;
    }

    /**
     * @todo move to service ?
     * updateCompany
     */
    public function updateCompany(mixed $root, array $request): Companies
    {
        $app = app(Apps::class);
        $company = Companies::getById((int) $request['id']);

        $company->hasCompanyPermission(auth()->user(), $app);

        if (! empty($request['input']['custom_fields'])) {
            $this->assertMayChangeSettings($company);
            $this->assertMaySaveSecrets($company, array_column($request['input']['custom_fields'], 'data', 'name'));
        }

        if (auth()->user()->isAdmin() && key_exists('users_id', $request['input'])) {
            $user = Users::getById($request['input']['users_id']);
            UsersRepository::belongsToThisApp($user, $app, $company) ;
        } else {
            $user = auth()->user();
        }

        $dto = Company::viaRequest($request['input'], $user);
        $company = new UpdateCompaniesAction($company, $user, $dto)->execute();

        self::syncTags(
            $company,
            $request['input'],
            $app,
            auth()->user(),
            $company
        );

        return $company;
    }

    public function attachFileToCompany(mixed $root, array $request): Companies
    {
        $app = app(Apps::class);
        $company = Companies::getById((int) $request['id']);

        $company->hasCompanyPermission(auth()->user(), $app);

        return $this->uploadFileToEntity(
            model: $company,
            app: $app,
            user: auth()->user(),
            request: $request
        );
    }

    public function updatePhotoProfile(mixed $root, array $request): Companies
    {
        $app = app(Apps::class);
        $company = Companies::getById($request['id']);

        $company->hasCompanyPermission(auth()->user(), $app);

        if (! auth()->user()->isAdmin()) {
            $company = Companies::getById($request['id']);
            CompaniesRepository::userAssociatedToCompany(
                $company,
                auth()->user()
            );
        }

        $this->uploadImageToEntity(
            $company,
            $app,
            auth()->user(),
            $request['file'],
            'photo'
        );

        return $company;
    }

    /**
     * deleteCompany
     */
    public function deleteCompany(mixed $root, array $request): bool
    {
        /**
         * @todo only super admin can do this
         */
        if (Users::where('default_company', $request['id'])->count()) {
            throw new Exception('You can not delete a company that has users associated');
        }

        if (! auth()->user()->isAdmin()) {
            throw new AuthorizationException('Only admin can delete companies, please contact your admin');
        }

        $user = Auth::user();
        $app = app(Apps::class);
        $company = Companies::getById($request['id']);
        CompaniesRepository::hasAccessToThisApp($company, $app);

        if (! $company->isOwner($user)) {
            CompaniesRepository::userMemberOfCompany($company, $user);
        }

        DeleteCompanyJob::dispatch($company->getId(), $user, $app);

        return true;
    }

    public function addUserToCompany(mixed $rootValue, array $request): bool
    {
        $app = app(Apps::class);
        $user = UsersRepository::getUserOfAppById((int) $request['user_id'], $app);
        $company = Companies::getById($request['id']);
        $branch = app(CompaniesBranches::class);
        $authUser = auth()->user();

        new AddUserCompanyAction(
            $authUser,
            $company,
            $app,
            $branch
        )->execute(collect([$user]), $request['rol_id'] ?? null);

        return true;
    }

    public function removeUserFromCompany(mixed $rootValue, array $request): bool
    {
        $app = app(Apps::class);
        $user = Users::getById($request['user_id']);
        $company = Companies::getById($request['id']);

        if ($company->users_id == $user->getId()) {
            throw new AuthenticationException('You can not remove yourself from the company');
        }

        CompaniesRepository::userAssociatedToCompany(
            $company,
            auth()->user()
        );

        $company->hasCompanyPermission(auth()->user(), $app);

        $branch = app(CompaniesBranches::class);

        $companyDefaultBranch = $company->defaultBranch()->first();

        //this happens if they we dont get a branch for via header for the current company (frontend needs to fix)
        if ($branch->companies_id != $company->getId() && $companyDefaultBranch) {
            $branch = $companyDefaultBranch;
        }

        if (is_object($branch)) {
            DB::transaction(function () use ($user, $company, $branch, $app) {
                $baseConditions = [
                    ['users_id', '=', $user->getKey()],
                    ['companies_id', '=', $company->getKey()],
                ];

                // Delete the specific branch association
                UsersAssociatedCompanies::where($baseConditions)
                    ->where('companies_branches_id', '=', $branch->getKey())
                    ->delete();

                // Check if there are no other branches associated (except the "0" branch)
                $hasOtherBranches = UsersAssociatedCompanies::where($baseConditions)
                    ->where('companies_branches_id', '!=', 0)
                    ->exists();

                if (! $hasOtherBranches) {
                    // Delete the "0" branch association
                    UsersAssociatedCompanies::where($baseConditions)
                        ->where('companies_branches_id', '=', 0)
                        ->delete();

                    // Delete associated apps
                    UsersAssociatedApps::where($baseConditions)
                        ->where('apps_id', '=', $app->getId())
                        ->delete();

                    if (! new ReassignDefaultCompanyAction($user, $app, $company)->execute()) {
                        new DeactivateUserAction($user, $app)->execute();
                    }
                }
            });

            return true;
        }

        return false;
    }

    public function addAddressToCompany(mixed $rootValue, array $request): CompaniesAddress
    {
        $app = app(Apps::class);
        $company = Companies::getById($request['id']);
        $addressInput = $request['input'];
        CompaniesRepository::userAssociatedToCompany(
            $company,
            auth()->user()
        );

        $company->hasCompanyPermission(auth()->user(), $app);

        $addressData = [
            'fullname' => $addressInput['fullname'] ?? '',
            'phone' => $addressInput['phone'] ?? '',
            'companies_id' => $company->getId(),
            'address' => $addressInput['address'],
            'address_2' => $addressInput['address_2'] ?? '',
            'city' => $addressInput['city'] ?? '',
            'county' => $addressInput['county'] ?? '',
            'state' => $addressInput['state'] ?? '',
            'zip' => $addressInput['zip'] ?? '',
            'city_id' => $addressInput['city_id'] ?? 0,
            'state_id' => $addressInput['state_id'] ?? 0,
            'countries_id' => $addressInput['country_id'] ?? 0,
            'latitude' => $addressInput['latitude'] ?? null,
            'longitude' => $addressInput['longitude'] ?? null,
            'is_default' => $addressInput['is_default'] ?? false,
        ];

        if (isset($addressInput['is_default']) && $addressInput['is_default']) {
            $company->addresses()->update(['is_default' => false]);
        }

        $address = $company->addresses()->create($addressData);

        return $address;
    }

    public function updateCompanyAddress(mixed $rootValue, array $request): CompaniesAddress
    {
        $company = Companies::getById($request['id']);
        $address = $company->addresses()->where('id', $request['address_id'])->notDeleted()->firstOrFail();
        $addressInput = $request['input'];

        CompaniesRepository::userAssociatedToCompany(
            $company,
            auth()->user()
        );

        if (! $address->is_default && isset($addressInput['is_default']) && $addressInput['is_default']) {
            $company->addresses()->update(['is_default' => false]);
        }

        $address->update([
            'fullname' => $addressInput['fullname'] ?? $address->fullname,
            'phone' => $addressInput['phone'] ?? $address->phone,
            'companies_id' => $company->getId(),
            'address' => $addressInput['address'] ?? $address->address,
            'address_2' => $addressInput['address_2'] ?? $address->address_2,
            'city' => $addressInput['city'] ?? $address->city,
            'county' => $addressInput['county'] ?? $address->county,
            'state' => $addressInput['state'] ?? $address->state,
            'zip' => $addressInput['zip'] ?? $address->zip,
            'city_id' => $addressInput['city_id'] ?? $address->city_id,
            'state_id' => $addressInput['state_id'] ?? $address->state_id,
            'countries_id' => $addressInput['country_id'] ?? $address->countries_id,
            'latitude' => $addressInput['latitude'] ?? $address->latitude,
            'longitude' => $addressInput['longitude'] ?? $address->longitude,
            'is_default' => $addressInput['is_default'] ?? $address->is_default,
        ]);

        return $address;
    }

    public function removeAddressFromCompany(mixed $rootValue, array $request): bool
    {
        $company = Companies::getById($request['id']);

        CompaniesRepository::userAssociatedToCompany(
            $company,
            auth()->user()
        );

        $address = $company->addresses()->where('id', $request['address_id'])->notDeleted()->firstOrFail();
        $address->delete();

        return true;
    }
}
