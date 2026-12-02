<?php

declare(strict_types=1);

namespace Kanvas\Guild\Organizations\Actions;

use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;

/**
 * Says which platform company an organization is: a B2B client is an organization on the seller's books and a
 * company with its own users, prices and orders. Any flow that starts from one and needs the other (a customer
 * PO's organization → the client's portal order) reads this link instead of matching names, emails or an ERP id.
 *
 * A company is one organization per owner: linking a second organization of the same owner to it is refused
 * rather than moved, because the first may already carry that client's history. Null unlinks.
 */
class LinkOrganizationToCompanyAction
{
    public function __construct(
        protected readonly Organization $organization,
        protected readonly ?Companies $company,
    ) {
    }

    public function execute(): Organization
    {
        if ($this->company === null) {
            $this->organization->linked_companies_id = null;
            $this->organization->saveOrFail();

            return $this->organization;
        }

        if ($this->company->getId() === (int) $this->organization->companies_id) {
            throw new ValidationException('An organization cannot be linked to the company whose books it is on.');
        }

        $taken = Organization::forLinkedCompany(
            $this->organization->app,
            $this->organization->company,
            $this->company,
        );

        if ($taken !== null && $taken->getId() !== $this->organization->getId()) {
            throw new ValidationException(
                "{$this->company->name} is already linked to the organization {$taken->name} (#{$taken->getId()})."
            );
        }

        if ((int) $this->organization->linked_companies_id !== $this->company->getId()) {
            $this->organization->linked_companies_id = $this->company->getId();
            $this->organization->saveOrFail();
        }

        return $this->organization;
    }
}
