<?php

declare(strict_types=1);

namespace App\GraphQL\Workflow\Concerns;

use Kanvas\Users\Models\Users;

trait HidesSecretValues
{
    private const string SECRET_NAMES = '/secret|token|password|key|auth|cookie|signature/i';

    /**
     * Everything for an admin; for anyone else, without the entries whose name says they hold a secret.
     */
    protected function visibleValues(mixed $values): mixed
    {
        $user = auth()->user();

        return $user instanceof Users && $user->isAdmin() ? $values : $this->withoutSecrets($values);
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
