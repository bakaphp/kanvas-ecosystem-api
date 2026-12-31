<?php

declare(strict_types=1);

namespace App\GraphQL\Workflow\Concerns;

use App\GraphQL\Concerns\ResolvesActingContext;

trait HidesSecretValues
{
    use ResolvesActingContext;

    /** `args` is what the calls of a recorded stack trace were given. */
    private const string SECRET_NAMES = '/secret|token|password|key|auth|cookie|signature|credential|^args$/i';

    /**
     * Everything for whoever may read credentials; for anyone else, without the entries whose name says they hold a secret.
     */
    protected function visibleValues(mixed $values): mixed
    {
        return $this->mayReadCredentials() ? $values : $this->withoutSecrets($values);
    }

    private function withoutSecrets(mixed $values): mixed
    {
        if (! is_array($values)) {
            return $values;
        }

        $visible = array_filter(
            $values,
            static fn (int|string $name): bool => preg_match(self::SECRET_NAMES, (string) $name) !== 1,
            ARRAY_FILTER_USE_KEY
        );

        return array_map($this->withoutSecrets(...), $visible);
    }
}
