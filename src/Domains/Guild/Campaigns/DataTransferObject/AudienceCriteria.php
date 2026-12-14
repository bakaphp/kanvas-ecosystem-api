<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Spatie\LaravelData\Data;

class AudienceCriteria extends Data
{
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
        $decoded = json_decode($json, true);

        if ($json !== '' && ! is_array($decoded)) {
            throw new ValidationException('The audience filters must be a JSON object.');
        }

        return self::from($decoded ?? []);
    }
}
