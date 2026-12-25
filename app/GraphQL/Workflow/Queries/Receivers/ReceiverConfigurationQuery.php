<?php

declare(strict_types=1);

namespace App\GraphQL\Workflow\Queries\Receivers;

use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Models\ReceiverWebhook;

class ReceiverConfigurationQuery
{
    private const string SECRET_NAMES = '/secret|token|password|key/i';

    public function __invoke(ReceiverWebhook $receiver): mixed
    {
        $configuration = $receiver->configuration;
        $user = auth()->user();

        if (! is_array($configuration) || ($user instanceof Users && $user->isAdmin())) {
            return $configuration;
        }

        return array_filter(
            $configuration,
            static fn (int|string $name): bool => preg_match(self::SECRET_NAMES, (string) $name) !== 1,
            ARRAY_FILTER_USE_KEY
        );
    }
}
