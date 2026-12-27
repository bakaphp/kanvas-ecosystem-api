<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Actions;

use Kanvas\Connectors\Elead\DataTransferObject\Customer;
use Kanvas\Connectors\Elead\Entities\Customer as CustomerEntity;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Connectors\Elead\Services\ConsentSyncService;
use Kanvas\Guild\Customers\Models\People;
use Throwable;

class SyncPeopleAction
{
    public function __construct(
        protected People $people
    ) {
    }

    public function execute(): CustomerEntity
    {
        $eLeadCustomerData = Customer::fromPeople($this->people)->toArray();

        try {
            $peopleCustomField = $this->people->getCustomField(CustomFieldEnum::CUSTOMER_ID->value);
            $eLeadCustomerId = $peopleCustomField ? (string) $peopleCustomField->value : null;
        } catch (Throwable $e) {
            $eLeadCustomerId = (string) $this->people->get(CustomFieldEnum::CUSTOMER_ID->value);
        }

        if (empty($eLeadCustomerId)) {
            $eLeadCustomer = CustomerEntity::create($this->people->app, $this->people->company, $eLeadCustomerData);
            $this->people->set(CustomFieldEnum::CUSTOMER_ID->value, $eLeadCustomer->id);
        } else {
            $eLeadCustomer = $this->fetchCustomer($eLeadCustomerId);
            $this->updateCustomer($eLeadCustomer, $eLeadCustomerData);
        }

        return $eLeadCustomer;
    }

    private function updateCustomer(CustomerEntity $customer, array $data): void
    {
        $consent = new ConsentSyncService($this->people);
        $customerId = (string) $customer->id;
        // Taken before the update, which overwrites them with its response.
        $emails = $customer->emails;
        $phones = $customer->phones;

        $data = $consent->settle($data, $emails, $phones);
        $customer->update($data);

        if ($consent->holds($data, $emails, $phones)) {
            $this->rememberConsent($consent->confirmed($data, $emails, $phones));

            return;
        }

        // Read back, never assumed: a mark Elead did not take would later read as a change made there.
        rescue(function () use ($consent, $data, $customerId): void {
            $stored = $this->fetchCustomer($customerId);
            $this->rememberConsent($consent->confirmed($data, $stored->emails, $stored->phones));
        });
    }

    /**
     * Never the cached copy: it can hide a mark the dealer just changed.
     */
    private function fetchCustomer(string $customerId): CustomerEntity
    {
        return CustomerEntity::getById(
            $this->people->app,
            $this->people->company,
            $customerId,
            fresh: true
        );
    }

    private function rememberConsent(array $marks): void
    {
        $this->people->set(CustomFieldEnum::CONSENT_LAST_SEEN->value, $marks);
    }
}
