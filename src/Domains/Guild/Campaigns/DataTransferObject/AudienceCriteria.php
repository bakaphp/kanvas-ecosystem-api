<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Spatie\LaravelData\Data;

class AudienceCriteria extends Data
{
    private const array FILTERS = ['verified_email', 'registered_from', 'registered_to', 'active_since', 'roles'];
    public const array DATE_FILTERS = ['registered_from', 'registered_to', 'active_since'];

    public function __construct(
        public readonly ?bool $verified_email = null,
        public readonly ?Carbon $registered_from = null,
        public readonly ?Carbon $registered_to = null,
        public readonly ?Carbon $active_since = null,
        public readonly array $roles = [],
    ) {
    }

    public static function fromJson(string $json): self
    {
        $decoded = $json === '' ? [] : json_decode($json, true);

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ValidationException('The audience filters must be a JSON object.');
        }

        return self::forFilters($decoded);
    }

    public static function forFilters(array $filters): self
    {
        // A filter that is not understood is refused, never dropped: without it the audience is every user.
        $unknown = array_diff(array_keys($filters), self::FILTERS);

        if ($unknown !== []) {
            throw new ValidationException(
                'Unknown audience filters: ' . implode(', ', $unknown) . '. Use ' . implode(', ', self::FILTERS) . '.'
            );
        }

        foreach (self::DATE_FILTERS as $name) {
            $value = $filters[$name] ?? null;

            // Cast as it is, a bare date takes the current time of day; the last day has to be a whole one.
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                $date = Carbon::parse($value);
                $filters[$name] = ($name === 'registered_to' ? $date->endOfDay() : $date)->toAtomString();
            }
        }

        $filters['roles'] ??= [];

        return self::from($filters);
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }
}
