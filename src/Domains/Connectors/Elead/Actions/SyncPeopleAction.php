<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Elead\Actions;

use Kanvas\Connectors\Elead\DataTransferObject\Customer;
use Kanvas\Connectors\Elead\Entities\Customer as CustomerEntity;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\CrmConsentService;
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
        $customerId = (string) $customer->id;
        $consent = new CrmConsentService($this->people, CustomFieldEnum::CONSENT_LAST_READ->value);
        $marksThere = CustomerEntity::consentMarks($customer->emails, $customer->phones);

        $data = $this->settleOptOuts($consent, $data, $marksThere);
        $marksPushed = CustomerEntity::consentMarks($data['emails'], $data['phones']);

        $customer->update($data);

        // Read back, never assumed: a mark Elead did not take would later read as a change made there.
        $consent->remember(
            $marksPushed,
            CrmConsentService::holds($marksPushed, $marksThere)
                ? $marksThere
                : rescue(fn (): array => $this->storedMarks($customerId))
        );
    }

    private function storedMarks(string $customerId): array
    {
        $stored = $this->fetchCustomer($customerId);

        return CustomerEntity::consentMarks($stored->emails, $stored->phones);
    }

    protected function settleOptOuts(CrmConsentService $consent, array $data, array $marksThere): array
    {
        foreach ($data['emails'] as $key => $email) {
            if (isset($email['doNotEmail'])) {
                $data['emails'][$key]['doNotEmail'] = $consent->settleForPush(
                    $email['address'],
                    true,
                    CrmConsentService::markFor($marksThere, $email['address'], true)
                );
            }
        }

        foreach ($data['phones'] as $key => $phone) {
            if (isset($phone['doNotText'])) {
                $data['phones'][$key]['doNotText'] = $consent->settleForPush(
                    $phone['number'],
                    false,
                    CrmConsentService::markFor($marksThere, $phone['number'], false)
                );
            }
        }

        return $data;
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
}
