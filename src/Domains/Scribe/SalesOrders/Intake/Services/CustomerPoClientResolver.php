<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Guild\Organizations\Services\OrganizationNameNormalizerService;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\ParsedCustomerPo;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedCompanies;

/**
 * Who the PO is from. A rep often forwards it, so the sender is not the client: the PO itself is read first.
 * The seller's portal clients are tried first (an organization linked to the client's own company,
 * LinkOrganizationToCompanyAction), then its other customers. Only a single answer counts: two candidates or
 * none is a PO for a person to look at, never a guess.
 */
class CustomerPoClientResolver
{
    private const int MIN_NAME_LENGTH = 4;
    private const int MAX_SIMILAR_NAMES = 3;

    /** @var array<string, Collection<int, Organization>> */
    private array $organizationsOfPeople = [];

    public function __construct(
        private readonly Apps $app,
        private readonly Companies $seller,
    ) {
    }

    public function resolve(ParsedCustomerPo $po, ?string $senderEmail = null): ?Organization
    {
        $emails = array_values(array_filter([$po->buyerEmail, $senderEmail]));
        $name = Str::lowerTrim($po->buyerName ?? $po->shipTo['name'] ?? '');

        return $this->amongClients($emails, $name)
            ?? $this->amongOtherCustomers($emails, $name)
            ?? $this->byObviousName($name);
    }

    /**
     * Customers whose name contains the PO's name or is contained in it, for a person to choose from when
     * nobody matched.
     *
     * @return list<string>
     */
    public function similarNames(ParsedCustomerPo $po): array
    {
        $name = Str::lowerTrim($po->buyerName ?? $po->shipTo['name'] ?? '');

        if (mb_strlen($name) < self::MIN_NAME_LENGTH) {
            return [];
        }

        return $this->customers()
            ->whereRaw('CHAR_LENGTH(TRIM(name)) >= ?', [self::MIN_NAME_LENGTH])
            ->where(
                fn (Builder $query) => $query
                    ->whereRaw('LOCATE(LOWER(TRIM(name)), ?) > 0', [$name])
                    ->orWhereRaw('LOCATE(?, LOWER(name)) > 0', [$name])
            )
            ->limit(self::MAX_SIMILAR_NAMES)
            ->pluck('name')
            ->map(fn (mixed $similar): string => (string) $similar)
            ->all();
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
                ?? $this->theOnly(Organization::findByEmailDomain($this->app, $this->seller, $email))
                ?? $this->theOnly($this->ofPersonWith($email));

            if ($found !== null) {
                return $found;
            }
        }

        return $name === '' ? null : $this->theOnly($this->customers()->where('name', $name)->limit(2)->get());
    }

    private function byObviousName(string $name): ?Organization
    {
        // Measured before joining, or "A B C" would be too short to compare.
        if (mb_strlen(self::comparableName($name, joinInitials: false)) < self::MIN_NAME_LENGTH) {
            return null;
        }

        $wanted = self::comparableName($name);

        // In order, so punctuation does not hide a name; a stored "ß", "æ" or "œ" is one character to LIKE.
        $letters = mb_str_split((string) preg_replace('/ss|ae|oe| /', '', $wanted));

        $match = $this->theOnly(
            $this->customers()
                ->select(['id', 'name'])
                ->where('name', 'like', '%' . implode('%', $letters) . '%')
                ->cursor()
                ->filter(fn (Organization $customer): bool => self::comparableName((string) $customer->name) === $wanted)
                ->take(2)
                ->collect()
        );

        return $match === null ? null : $this->customers()->find($match->getId());
    }

    private static function comparableName(string $name, bool $joinInitials = true): string
    {
        $plain = str_replace(['.', "'"], '', Str::lower(Str::ascii(OrganizationNameNormalizerService::normalize($name))));

        // "A B C Supplies" is "ABC Supplies" typed apart.
        if ($joinInitials) {
            $plain = (string) preg_replace('/\b([a-z]) (?=[a-z]\b)/', '$1', $plain);
        }

        $words = preg_replace('/[^a-z0-9]+/', ' ', $plain);

        return Str::chopStart(trim($words), 'the ');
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
     * Whether the PO came from the client itself (its own address, its domain, a user of its company, one of
     * its people) rather than a rep forwarding it: that is the authorized signer a customer PO needs to be
     * confirmed.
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
     * The organization's own email, then the email domain it answers to, then a user of the client's company
     * (the person who places portal orders is often the one who emails the PO), then one of the people on
     * file for it: an organization has several, and the PO is printed with one of theirs.
     *
     * @param Collection<int, Organization> $clients
     */
    private function byEmail(Collection $clients, string $email): ?Organization
    {
        $email = Str::lowerTrim($email);
        $byOwnEmail = $this->theOnly(
            $clients->filter(fn (Organization $client): bool => Str::lowerTrim($client->email) === $email)
        );

        return $byOwnEmail
            ?? $this->theOnlyAmong($clients, Organization::findByEmailDomain($this->app, $this->seller, $email))
            ?? $this->byCompanyUser($clients, $email)
            ?? $this->theOnlyAmong($clients, $this->ofPersonWith($email));
    }

    /**
     * Asked once per address: the portal clients and the other customers both read it.
     *
     * @return Collection<int, Organization>
     */
    private function ofPersonWith(string $email): Collection
    {
        return $this->organizationsOfPeople[Str::lowerTrim($email)]
            ??= Organization::findByPersonEmail($this->app, $this->seller, $email);
    }

    /**
     * @param Collection<int, Organization> $clients
     */
    private function byCompanyUser(Collection $clients, string $email): ?Organization
    {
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

        return $this->theOnly($clients->filter(
            fn (Organization $client): bool => in_array((int) $client->linked_companies_id, $userCompanyIds, true)
        ));
    }

    /**
     * @param Collection<int, Organization> $clients
     * @param Collection<int, Organization> $found
     */
    private function theOnlyAmong(Collection $clients, Collection $found): ?Organization
    {
        $ids = $found->map(fn (Organization $organization): int => (int) $organization->getId())->all();

        return $this->theOnly(
            $clients->filter(fn (Organization $client): bool => in_array((int) $client->getId(), $ids, true))
        );
    }
}
