<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\CRM;

use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Enums\PeopleMatchByEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\MatchesPeople;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesFilesystemForTool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Find People Bulk', category: 'crm', readOnly: true)]
class FindPeopleBulkTool extends Tool
{
    use HasKanvasContext;
    use MatchesPeople;
    use ResolvesFilesystemForTool;
    use TrackByInputs;

    /** A longer result is the export's job: every row past this is tokens spent on a list nobody reads in chat. */
    private const int MAX_RESULTS_IN_REPLY = 100;

    protected string $name = 'find_people_bulk';

    protected ?string $description = 'Look up MANY people at once in the contacts directory, by name, email or '
        . 'phone. ALWAYS use this '
        . 'instead of calling find_person once per value whenever you have more than one to check — '
        . 'cross-referencing a spreadsheet/CSV column, checking an attendee list, "which of these people do'
        . ' we already have". Two ways to give the list: type it in names, or — for an ATTACHED FILE — pass'
        . ' its filesystem_id and the column to read, and the whole column is read on the server however '
        . 'long it is (never retype rows from a file, and never rely on the part of a large file you can '
        . 'see). Each value is matched as what it is: an email or a phone number exactly, anything else as '
        . 'a name. Returns one row per value, in the order given, each with found=true/false and any '
        . 'matching person_id, email, phone and organization. A match with team_member: true is someone who '
        . 'works at the company.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'names',
                type: PropertyType::STRING,
                description: 'The values to look up — names, emails or phone numbers — separated by commas or new '
                    . 'lines, e.g. "Jorgelina Durán, sandra@example.com, 809-555-0101". Up to 100 names per call. '
                    . 'Omit when reading the list from a file.',
                required: false,
            ),
            new ToolProperty(
                name: 'filesystem_id',
                type: PropertyType::INTEGER,
                description: 'Read the list from this attached file (CSV or spreadsheet) instead of names. Use the '
                    . 'filesystem_id from the attachment marker. Requires column.',
                required: false,
            ),
            new ToolProperty(
                name: 'column',
                type: PropertyType::STRING,
                description: 'With filesystem_id: the header of the column to read, e.g. "Email".',
                required: false,
            ),
            new ToolProperty(
                name: 'match_by',
                type: PropertyType::STRING,
                description: 'Force how every value is matched. Omit to let each value decide for itself.',
                required: false,
                enum: array_column(PeopleMatchByEnum::cases(), 'value'),
            ),
            new ToolProperty(
                name: 'max_matches_per_name',
                type: PropertyType::INTEGER,
                description: 'How many candidate matches to return per value. Defaults to 3, max 10.',
                required: false,
            ),
            ...$this->tenantCompanyProperty(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(
        ?string $names = null,
        ?int $max_matches_per_name = null,
        ?int $filesystem_id = null,
        ?string $column = null,
        ?string $match_by = null,
        ?int $tenant_company_id = null
    ): array {
        if (($refusal = $this->narrowReadScope($tenant_company_id)) !== null) {
            return $refusal;
        }

        try {
            $values = $this->valuesToLookUp($names, $filesystem_id, $column);
        } catch (ValidationException $e) {
            return ['error' => $e->getMessage()];
        }

        $results = $this->matchPeople(
            $this->app,
            $this->auditedReadScope(),
            $values,
            $max_matches_per_name,
            PeopleMatchByEnum::tryFrom(Str::lowerTrim($match_by)),
        );

        if ($results['searched'] === 0 && $results['names_not_checked'] === 0) {
            return [
                ...$results,
                'error' => $filesystem_id !== null
                    ? 'That column holds no values to look up.'
                    : 'Provide at least one value, separated by commas or new lines.',
            ];
        }

        return $this->fitToReply($results);
    }

    /**
     * @return list<string>
     */
    private function valuesToLookUp(?string $names, ?int $filesystemId, ?string $column): array
    {
        if ($filesystemId === null) {
            return $this->typedValues($names);
        }

        $column = Str::trimToNull($column);

        if ($column === null) {
            throw new ValidationException('Pass column: the header of the column to read from the file.');
        }

        return $this->tenantFileColumn($filesystemId, $column);
    }

    /**
     * @param array<string, mixed> $results what matchPeople() returned
     *
     * @return array<string, mixed>
     */
    private function fitToReply(array $results): array
    {
        $notes = [
            'One row per value, in the order given. found=false means that person is not in this company\'s '
            . 'directory — report them as blank/not found. Do NOT retry those values one at a time, the answer '
            . 'will be the same.',
        ];

        if ($results['names_not_checked'] > 0) {
            $notes[] = sprintf(
                '%d names were NOT looked up: names are matched %d per call. For a longer list match on its email '
                . 'or phone column instead, or use export_records with record_type people_match.',
                $results['names_not_checked'],
                self::BULK_MAX_TERMS,
            );
        }

        $reply = [
            'searched' => $results['searched'],
            'matched' => $results['matched'],
            'not_found_count' => count($results['not_found']),
            'names_not_checked' => $results['names_not_checked'],
        ];

        if ($results['searched'] > self::MAX_RESULTS_IN_REPLY) {
            $notes[] = sprintf(
                'The counts cover all %d values; only the first %d rows are listed here. For every row as a '
                . 'file, call export_records with record_type people_match and the same filesystem_id and column.',
                $results['searched'],
                self::MAX_RESULTS_IN_REPLY,
            );
        }

        return [
            ...$reply,
            'not_found' => array_slice($results['not_found'], 0, self::MAX_RESULTS_IN_REPLY),
            'results' => array_slice($results['results'], 0, self::MAX_RESULTS_IN_REPLY),
            'note' => implode(' ', $notes),
        ];
    }
}
