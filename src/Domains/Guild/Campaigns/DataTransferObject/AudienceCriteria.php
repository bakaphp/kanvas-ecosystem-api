<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Spatie\LaravelData\Data;

class AudienceCriteria extends Data
{
    private const array FILTERS = ['verified_email', 'registered_from', 'registered_to', 'active_since', 'roles'];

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

        // A filter that is not understood is refused, never dropped: without it the audience is every user.
        $unknown = array_diff(array_keys($decoded), self::FILTERS);

        if ($unknown !== []) {
            throw new ValidationException(
                'Unknown audience filters: ' . implode(', ', $unknown) . '. Use ' . implode(', ', self::FILTERS) . '.'
            );
        }

        return self::from($decoded);
    }
}
