<?php

declare(strict_types=1);

namespace Kanvas\Connectors\NetSuite\Actions;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Companies\Actions\CreateCompaniesAction;
use Kanvas\Companies\DataTransferObject\Company;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Connectors\NetSuite\Enums\CustomFieldEnum;
use Kanvas\Connectors\NetSuite\Services\NetSuiteCustomerService;
use Kanvas\Inventory\Support\Setup;
use Kanvas\Users\Actions\AddAdminsToCompanyAction;
use Kanvas\Users\Actions\AssignCompanyAction;

class SyncNetSuiteCustomerWithCompanyAction
{
    protected NetSuiteCustomerService $service;

    public function __construct(
        protected AppInterface $app,
        protected CompanyInterface $company
    ) {
        $this->service = new NetSuiteCustomerService($app, $company);
    }

    public function execute(int|string $customerId): Companies
    {
        $linkCompany = Companies::getByCustomField(
            CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value,
            $customerId
        );

        $customerInfo = $this->service->getCustomerById($customerId);
        $companyName = $customerInfo->entityId ?? $customerInfo->companyName;

        if ($linkCompany) {
            $linkCompany->name = $companyName;
            $linkCompany->email = $customerInfo->email;
            $linkCompany->disableWorkflows();
            $linkCompany->saveOrFail();
            $this->linkOrganization($linkCompany, $customerId);

            return $linkCompany;
        }

        $company = CompaniesRepository::getCompanyByNameAndApp(
            $companyName,
            $this->app
        );

        if ($company) {
            $company->set(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value, $customerId);
            $this->linkOrganization($company, $customerId);

            return $company;
        }

        $adminUser = $this->app->keys()->firstOrFail()->user;

        $createCompany = new CreateCompaniesAction(
            new Company(
                user: $adminUser,
                name: $companyName,
                email: $customerInfo->email
            )
        );

        $company = $createCompany->execute();
        $company->set(CustomFieldEnum::NET_SUITE_CUSTOMER_ID->value, $customerId);

        $branch = $company->defaultBranch;
        $role = RolesRepository::getByMixedParamFromCompany(
            param: RolesEnums::ADMIN->value,
            app: $this->app
        );

        $action = new AssignCompanyAction($company->user, $branch, $role);
        $action->execute();

        (new Setup(
            $this->app,
            $company->user,
            $company
        ))->run();

        (new AddAdminsToCompanyAction($this->app, $adminUser, $company, $branch))->execute();
        $this->linkOrganization($company, $customerId);

        return $company;
    }

    private function linkOrganization(Companies $client, int|string $customerId): void
    {
        new LinkNetSuiteClientCompanyAction($this->app, $this->company)->fromCompany($client, (string) $customerId);
    }
}
