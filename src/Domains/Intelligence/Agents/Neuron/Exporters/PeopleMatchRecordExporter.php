<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Exporters;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Intelligence\Agents\Neuron\Exporters\Traits\ReadsExportFilters;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\MatchesPeople;
use Override;

/**
 * Cross-references a caller-supplied list of names, emails or phones against the contacts directory and
 * exports the verdict. Unlike every other exporter here the row SET comes from the caller, but the cells
 * still come from the DB — the model contributes values to look up, never a found/not-found answer, so
 * the file can't launder a guess as a lookup.
 *
 * One row per input value, in the order given, so the result joins straight back onto the caller's
 * own spreadsheet — which is why the ceiling here is a whole list rather than one query's worth:
 * three files of 100 rows don't join back onto anything. A list read from a file keeps a row for every
 * row of the file, blanks and repeats included, for the same reason.
 */
class PeopleMatchRecordExporter implements RecordExporterInterface
{
    use MatchesPeople;
    use ReadsExportFilters;

    #[Override]
    public function type(): string
    {
        return 'people_match';
    }

    #[Override]
    public function filtersHint(): string
    {
        return sprintf(
            'EVERY value to cross-reference in ONE call, never split across calls (that hands the user one '
            . 'file per batch). Either names — names, emails or phones typed out, separated by commas or new '
            . 'lines — or, for an attached file, filesystem_id + column (the header to read), which reads the '
            . 'whole column on the server; optional match_by name|email|phone. Emails and phones have no '
            . 'limit, names up to %d per export. One row per value in the order given with Found yes/no',
            self::BULK_MAX_BATCHED_TERMS,
        );
    }

    #[Override]
    public function headers(): array
    {
        return ['Looked Up', 'Found', 'Person ID', 'Email', 'Phone', 'Organization', 'Candidates', 'Person'];
    }

    #[Override]
    public function rows(Apps $app, Companies|CompanyScope $company, array $filters): array
    {
        $fromFile = $filters[self::FILE_VALUES_FILTER] ?? null;
        $values = is_array($fromFile)
            ? array_map(strval(...), array_values($fromFile))
            : $this->typedValues($this->filterString($filters, 'names'));

        if ($values === []) {
            throw new ValidationException(
                'names is required to export people_match — pass every value to check in one call, separated '
                . 'by commas or new lines, or filesystem_id + column to read them from an attached file.',
            );
        }

        $matchBy = PeopleMatchByEnum::tryFrom(Str::lowerTrim($this->filterString($filters, 'match_by')));
        $matches = $this->matchPeople(
            $app,
            $company,
            $values,
            matchBy: $matchBy,
            maxNames: self::BULK_MAX_BATCHED_TERMS,
        );

        if ($matches['names_not_checked'] > 0) {
            throw new ValidationException(sprintf(
                'people_match takes at most %d names per export. Split the list into batches and export each '
                . 'one, or match on an email or phone column, which has no limit.',
                self::BULK_MAX_BATCHED_TERMS,
            ));
        }

        if ($matches['searched'] === 0) {
            throw new ValidationException(
                'None of the values were usable — pass real names, emails or phones.',
            );
        }

        $results = is_array($fromFile)
            ? array_map(
                fn (?array $result, string $value): array => $result ?? [
                    'query' => trim($value),
                    'found' => false,
                    'matches' => [],
                ],
                $this->resultsPerValue($values, $matches['results'], $matchBy),
                $values,
            )
            : $matches['results'];

        return array_map(
            function (array $result): array {
                $best = $result['matches'][0] ?? null;

                return [
                    $result['query'],
                    $result['found'] ? 'Yes' : 'No',
                    $best['person_id'] ?? '',
                    $best['email'] ?? '',
                    $best['phone'] ?? '',
                    $best['organization'] ?? '',
                    count($result['matches']),
                    $best['name'] ?? '',
                ];
            },
            $results,
        );
    }
}
