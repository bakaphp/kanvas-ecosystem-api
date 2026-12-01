<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPo;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedCompanies;

/**
 * Who the PO is from. A rep often forwards it, so the sender is not the client: the PO itself is read first.
 * The seller's portal clients are tried first (an organization linked to the client's own company,
 * LinkOrganizationToCompanyAction), then its other customers. Only an exact answer counts: two candidates or
 * none is a PO for a person to look at, never a guess.
 */
class CustomerPoClientResolver
{
    public function __construct(
        private readonly Apps $app,
        private readonly Companies $seller,
    ) {
    }

    public function resolve(ParsedCustomerPo $po, ?string $senderEmail = null): ?Organization
    {
        $emails = array_values(array_filter([$po->buyerEmail, $senderEmail]));
        $name = Str::lowerTrim($po->buyerName ?? $po->shipTo['name'] ?? '');

        return $this->amongClients($emails, $name) ?? $this->amongOtherCustomers($emails, $name);
    }

    /**
     * @param list<string> $emails
     */
    private function amongClients(array $emails, string $name): ?Organization
    {
        $clients = $this->clients();

        foreach ($emails as $email) {
            $byEmail = $this->byEmail($clients, $email);

            if ($byEmail !== null) {
                return $byEmail;
            }
        }

        $byName = $name === ''
            ? collect()
            : $clients->filter(fn (Organization $client): bool => Str::lowerTrim($client->name) === $name);

        return $this->theOnly($byName);
    }

    /**
     * A customer with no portal company is still a customer. A seller can have tens of thousands of
     * organizations, so they are asked for by what the PO says, never loaded to be searched.
     *
     * @param list<string> $emails
     */
    private function amongOtherCustomers(array $emails, string $name): ?Organization
    {
        foreach ($emails as $email) {
            $found = $this->theOnly($this->customers()->where('email', $email)->limit(2)->get())
                ?? $this->theOnly(Organization::findByEmailDomain($this->app, $this->seller, $email));

            if ($found !== null) {
                return $found;
            }
        }

        return $name === '' ? null : $this->theOnly($this->customers()->where('name', $name)->limit(2)->get());
    }

    /**
     * @param Collection<int, Organization> $found
     */
    private function theOnly(Collection $found): ?Organization
    {
        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * The seller's own organizations and no one else's. Ids, not the models: a company model is widened to
     * every company under an app key.
     *
     * @return Builder<Organization>
     */
    public function customers(): Builder
    {
        return Organization::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->seller->getId())
            ->notDeleted();
    }

    /**
     * Whether the PO came from the client itself (its own address, its domain, a user of its company) rather
     * than a rep forwarding it: that is the authorized signer a customer PO needs to be confirmed.
     */
    public function sentByClient(Organization $customer, ?string $senderEmail): bool
    {
        return $senderEmail !== null
            && $this->byEmail(collect([$customer]), $senderEmail)?->getId() === $customer->getId();
    }

    /**
     * @return Collection<int, Organization>
     */
    public function clients(): Collection
    {
        return $this->customers()
            ->whereNotNull('linked_companies_id')
            ->get();
    }

    /**
     * The organization's own email, then the email domain it answers to, then a user of the client's company:
     * the person who places portal orders is often the one who emails the PO.
     *
     * @param Collection<int, Organization> $clients
     */
    private function byEmail(Collection $clients, string $email): ?Organization
    {
        $email = Str::lowerTrim($email);
        $byOwnEmail = $this->theOnly(
            $clients->filter(fn (Organization $client): bool => Str::lowerTrim($client->email) === $email)
        );

        if ($byOwnEmail !== null) {
            return $byOwnEmail;
        }

        $byDomain = $this->theOnly(
            Organization::findByEmailDomain($this->app, $this->seller, $email)
                ->filter(fn (Organization $organization): bool => $clients->contains('id', $organization->getId()))
        );

        if ($byDomain !== null) {
            return $clients->firstWhere('id', $byDomain->getId());
        }

        $user = Users::query()->where('email', $email)->where('is_deleted', 0)->first();

        if ($user === null) {
            return null;
        }

        $userCompanyIds = UsersAssociatedCompanies::query()
            ->where('users_id', $user->getId())
            ->where('is_deleted', 0)
            ->pluck('companies_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $byUser = $clients->filter(
            fn (Organization $client): bool => in_array((int) $client->linked_companies_id, $userCompanyIds, true)
        );

        return $this->theOnly($byUser);
    }
}
