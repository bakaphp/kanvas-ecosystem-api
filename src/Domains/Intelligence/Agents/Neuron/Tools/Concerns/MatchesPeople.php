<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Guild\Customers\Contracts\PeopleCandidateSourceInterface;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Search\PeopleCandidateSourceResolver;
use Kanvas\Guild\Customers\Search\PeopleContactLookup;
use Kanvas\Guild\Search\MatchesBulkNameTerms;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ExtractsPersonContacts;
use Kanvas\Intelligence\Agents\Support\TeamMemberFlags;

/**
 * The one matching pass behind both find_people_bulk and the people_match export. They have to share
 * it: an agent that answers "Jorgelina is in the directory" in chat and then hands over a CSV saying
 * she isn't is worse than either surface alone.
 */
trait MatchesPeople
{
    use ExtractsPersonContacts;
    use MatchesBulkNameTerms;

    /**
     * Each value is matched as what it is — an email, a phone or a name — unless $matchBy forces one.
     * Emails and phones are exact and cheap, so a list of them has no ceiling here; names are scored
     * against candidates and keep theirs ($maxNames), with the overflow counted in `names_not_checked`
     * rather than dropped unseen.
     *
     * One result per distinct value, in the order first seen.
     *
     * @param list<string> $values
     *
     * @return array{
     *     searched: int,
     *     matched: int,
     *     not_found: list<string>,
     *     names_not_checked: int,
     *     results: list<array<string, mixed>>
     * }
     */
    protected function matchPeople(
        Apps $app,
        Companies|CompanyScope $company,
        array $values,
        ?int $maxMatchesPerValue = null,
        ?PeopleMatchByEnum $matchBy = null,
        ?int $maxNames = null,
    ): array {
        $maxMatches = $this->clampBulkMatchesPerTerm($maxMatchesPerValue);
        $queries = $this->distinctQueries($values, $matchBy);
        $names = array_filter($queries, fn (array $query): bool => $query['kind'] === PeopleMatchByEnum::NAME);
        $nameLimit = $maxNames ?? static::BULK_MAX_TERMS;
        $teamMembers = new TeamMemberFlags($app);

        $byName = $this->matchPeopleByName(
            $app,
            $company,
            implode("\n", array_map(fn (array $query): string => $this->asOneTerm($query['query']), $names)),
            $maxMatches,
            $nameLimit,
            $teamMembers,
        );
        $nameMatches = [];

        foreach ($byName['results'] as $result) {
            $nameMatches[$this->queryKey($result['query'], PeopleMatchByEnum::NAME)] = $result['matches'];
        }

        $byContact = new PeopleContactLookup()->find(
            $app,
            $company,
            $this->normalizedOfKind($queries, PeopleMatchByEnum::EMAIL),
            $this->normalizedOfKind($queries, PeopleMatchByEnum::PHONE),
            fn (People $person): array => $this->presentMatchedPerson($person, $company, $teamMembers),
            $maxMatches,
        );

        $results = [];
        $notFound = [];

        foreach ($queries as $key => $query) {
            if ($query['kind'] === PeopleMatchByEnum::NAME && ! array_key_exists($key, $nameMatches)) {
                continue;
            }

            $matches = $query['kind'] === PeopleMatchByEnum::NAME
                ? $nameMatches[$key]
                : array_map(
                    fn (array $person): array => [...$person, 'matched_on' => $query['kind']->value],
                    $byContact[$query['kind']->value][$query['normalized']] ?? [],
                );

            if ($matches === []) {
                $notFound[] = $query['query'];
            }

            $results[] = [
                'query' => $query['query'],
                'found' => $matches !== [],
                'matches' => $matches,
            ];
        }

        return [
            'searched' => count($results),
            'matched' => count($results) - count($notFound),
            'not_found' => $notFound,
            'names_not_checked' => max(0, count($names) - $nameLimit),
            'results' => $results,
        ];
    }

    /**
     * @return list<string>
     */
    protected function typedValues(?string $list): array
    {
        return preg_split(static::BULK_LIST_SEPARATORS, (string) $list, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The results spread back over the caller's own rows: one entry per value, in the order given,
     * null where a row was blank or its name went unchecked. What lets an export join onto the file.
     *
     * @param list<string> $values
     * @param list<array<string, mixed>> $results
     *
     * @return list<array<string, mixed>|null>
     */
    protected function resultsPerValue(array $values, array $results, ?PeopleMatchByEnum $matchBy = null): array
    {
        $byKey = [];

        $keyOf = fn (string $value): string => $this->queryKey($value, $matchBy ?? PeopleMatchByEnum::detect($value));

        foreach ($results as $result) {
            $byKey[$keyOf($result['query'])] = $result;
        }

        return array_map(
            function (string $value) use ($byKey, $keyOf): ?array {
                $value = trim($value);

                return $value === '' ? null : $byKey[$keyOf($value)] ?? null;
            },
            $values,
        );
    }

    /**
     * $maxTerms raises the ceiling past one query's worth; the list is always resolved in batches of
     * BULK_MAX_TERMS because BULK_MAX_CANDIDATE_ROWS is a per-QUERY budget — one prefilter over too
     * many names fills it with whatever a common surname pulled in, and a name that does match comes
     * back "not found". Dedup happens once over the whole list, before chunking.
     *
     * @return array{searched: int, matched: int, not_found: list<string>, results: list<array<string, mixed>>}
     */
    private function matchPeopleByName(
        Apps $app,
        Companies|CompanyScope $company,
        string $names,
        int $maxMatches,
        int $maxTerms,
        TeamMemberFlags $teamMembers,
    ): array {
        $merged = [
            'searched' => 0,
            'matched' => 0,
            'not_found' => [],
            'results' => [],
        ];

        $batches = array_chunk($this->parseBulkTerms($names, $maxTerms), static::BULK_MAX_TERMS);

        foreach ($batches as $terms) {
            $batch = $this->assembleBulkResults(
                $terms,
                $this->fetchPeopleCandidates($app, $company, $terms),
                $maxMatches,
                fn (People $person, int $score): array => [
                    ...$this->presentMatchedPerson($person, $company, $teamMembers),
                    'matched_tokens' => $score,
                ],
                tieBreak: $this->reachableFirst(...),
            );

            $merged['searched'] += $batch['searched'];
            $merged['matched'] += $batch['matched'];
            $merged['not_found'] = [...$merged['not_found'], ...$batch['not_found']];
            $merged['results'] = [...$merged['results'], ...$batch['results']];
        }

        return $merged;
    }

    /**
     * Between two people who match a name equally well, the one with a phone comes first, then the
     * one updated last: a duplicate contact with only an email must not hide the one an agent can
     * call when it asks for a single match.
     */
    private function reachableFirst(People $a, People $b): int
    {
        return ($this->primaryPhone($b) !== null) <=> ($this->primaryPhone($a) !== null)
            ?: ($b->updated_at?->getTimestamp() ?? 0) <=> ($a->updated_at?->getTimestamp() ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentMatchedPerson(
        People $person,
        Companies|CompanyScope $company,
        TeamMemberFlags $teamMembers,
    ): array {
        return [
            'person_id' => $person->getId(),
            'name' => $person->getName(),
            'email' => $this->primaryEmail($person),
            'phone' => $this->primaryPhone($person),
            'organization' => $person->organizations->first()?->name,
            ...($company instanceof CompanyScope ? $company->tenantLabelFor((int) $person->companies_id) : []),
            ...$teamMembers->for($person),
        ];
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, array{query: string, kind: PeopleMatchByEnum, normalized: string}> keyed by queryKey()
     */
    private function distinctQueries(array $values, ?PeopleMatchByEnum $matchBy): array
    {
        $queries = [];

        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $kind = $matchBy ?? PeopleMatchByEnum::detect($value);
            $normalized = $this->normalized($value, $kind);

            if ($normalized === '') {
                continue;
            }

            $queries[$kind->value . ':' . $normalized] ??= [
                'query' => $value,
                'kind' => $kind,
                'normalized' => $normalized,
            ];
        }

        return $queries;
    }

    private function queryKey(string $value, PeopleMatchByEnum $kind): string
    {
        return $kind->value . ':' . $this->normalized($value, $kind);
    }

    private function normalized(string $value, PeopleMatchByEnum $kind): string
    {
        return $kind === PeopleMatchByEnum::NAME
            ? implode(' ', $this->matchTokens($value))
            : $kind->normalize($value);
    }

    /**
     * @param array<string, array{query: string, kind: PeopleMatchByEnum, normalized: string}> $queries
     *
     * @return list<string>
     */
    private function normalizedOfKind(array $queries, PeopleMatchByEnum $kind): array
    {
        return array_values(array_map(
            fn (array $query): string => $query['normalized'],
            array_filter($queries, fn (array $query): bool => $query['kind'] === $kind),
        ));
    }

    /** The name list is split on these, so one that sits inside a name ("Pérez, Juan") must not survive. */
    private function asOneTerm(string $name): string
    {
        return trim((string) preg_replace(static::BULK_LIST_SEPARATORS, ' ', $name));
    }

    /**
     * @param list<array{query: string, tokens: list<string>}> $terms
     *
     * @return list<array{record: People, tokens: list<string>}>
     */
    private function fetchPeopleCandidates(Apps $app, Companies|CompanyScope $company, array $terms): array
    {
        return $this->candidateSource($app)
            ->candidatesFor($app, $company, $terms)
            ->map(fn (People $person): array => [
                'record' => $person,
                'tokens' => $this->matchTokens($person->getName() . ' ' . (string) $person->name),
            ])
            ->all();
    }

    protected function candidateSource(Apps $app): PeopleCandidateSourceInterface
    {
        return new PeopleCandidateSourceResolver()->for($app);
    }
}
