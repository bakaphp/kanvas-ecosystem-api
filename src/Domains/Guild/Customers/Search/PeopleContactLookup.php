<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Search;

use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;

/**
 * Resolves a whole list of emails and phones to the people who hold them. An exact match on a contact,
 * unlike a name, so there is no scoring: a value either belongs to someone in the directory or it does not.
 *
 * Its own query rather than PeoplesRepository::getByAnyContact(): that one asks "which people have any
 * of these" through an EXISTS per person, and measured 4.7s a pass on a 57k-person company against
 * 0.2s for the join here, which also says WHICH value each person matched. A pass costs the same
 * whatever the size of its list, so a long list is a few passes, and each is presented and released
 * before the next so a list where everyone matches never holds every model at once.
 */
class PeopleContactLookup
{
    use HydratesPeopleCandidates;

    private const int BATCH = 2000;

    /**
     * @param list<string> $emails as PeopleMatchByEnum::EMAIL normalizes them
     * @param list<string> $phones as PeopleMatchByEnum::PHONE normalizes them
     * @param callable(People): array<string, mixed> $present
     *
     * @return array<string, array<string, list<array<string, mixed>>>> presented people, oldest first, by kind
     *                                                                   (`email` / `phone`) then normalized value
     */
    public function find(
        Apps $app,
        Companies|CompanyScope $company,
        array $emails,
        array $phones,
        callable $present,
        int $maxPerValue,
    ): array {
        $lists = [
            PeopleMatchByEnum::EMAIL->value => $emails,
            PeopleMatchByEnum::PHONE->value => $phones,
        ];
        $found = [];

        foreach ($lists as $kind => $values) {
            $found[$kind] = [];

            foreach (array_chunk($values, self::BATCH) as $batch) {
                $holders = $this->holders(
                    $app,
                    $company,
                    PeopleMatchByEnum::from($kind),
                    $batch,
                    $maxPerValue,
                );
                $found[$kind] += $this->presentHolders(
                    $app,
                    $company,
                    $holders,
                    $present,
                );
            }
        }

        return $found;
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, list<int>> people ids per normalized value
     */
    private function holders(
        Apps $app,
        Companies|CompanyScope $company,
        PeopleMatchByEnum $kind,
        array $values,
        int $maxPerValue,
    ): array {
        // The stored value is put in SQL into the form Contact::normalizeValue() compares in — lowercase
        // for an email, the last ten digits for a phone — so a number saved with its country code or its
        // punctuation, or an email kept in the case it was typed, is still found.
        [$types, $column] = $kind === PeopleMatchByEnum::EMAIL
            ? [Contact::EMAIL_TYPES, 'LOWER(c.value)']
            : [Contact::PHONE_TYPES, "RIGHT(REGEXP_REPLACE(c.value, '[^0-9]', ''), 10)"];

        $rows = People::query()
            ->join('peoples_contacts as c', 'c.peoples_id', '=', 'peoples.id')
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->where('c.is_deleted', 0)
            ->whereIn('c.contacts_types_id', $types)
            ->whereIn(DB::raw($column), $values)
            ->orderBy('peoples.id')
            ->toBase()
            ->get(['peoples.id as people_id', 'c.value as value']);

        $wanted = array_flip($values);
        $holders = [];

        foreach ($rows as $row) {
            $value = $kind->normalize((string) $row->value);
            $id = (int) $row->people_id;

            if (! isset($wanted[$value]) || in_array($id, $holders[$value] ?? [], true)) {
                continue;
            }

            if (count($holders[$value] ?? []) < $maxPerValue) {
                $holders[$value][] = $id;
            }
        }

        return $holders;
    }

    /**
     * @param array<string, list<int>> $holders
     * @param callable(People): array<string, mixed> $present
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function presentHolders(
        Apps $app,
        Companies|CompanyScope $company,
        array $holders,
        callable $present,
    ): array {
        if ($holders === []) {
            return [];
        }

        $ids = array_values(array_unique(array_merge(...array_values($holders))));
        $people = $this->hydrateCandidates($app, $company, $ids)
            ->keyBy(fn (People $person): int => (int) $person->getId());

        return array_map(
            fn (array $ids): array => array_values(array_filter(array_map(
                fn (int $id): ?array => $people->has($id) ? $present($people->get($id)) : null,
                $ids,
            ))),
            $holders,
        );
    }
}
