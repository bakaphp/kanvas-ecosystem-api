<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Support;

use Illuminate\Support\Str;
use Kanvas\Workflow\Jobs\ProcessWebhookJob;
use Kanvas\Workflow\Models\WorkflowAction;

final class ReceiverSharedSecret
{
    /**
     * Adds a `shared_secret` to a new receiver whose job asks for one, unless it brings its own.
     */
    public static function addTo(?array $configuration, WorkflowAction $action): ?array
    {
        return self::isMissing($configuration, $action)
            ? [...($configuration ?? []), 'shared_secret' => Str::random(40)]
            : $configuration;
    }

    /**
     * An edit that leaves the secret out does not drop it.
     */
    public static function keep(?array $configuration, WorkflowAction $action, ?array $stored): ?array
    {
        $secret = $stored['shared_secret'] ?? null;

        return is_scalar($secret) && filled($secret) && self::isMissing($configuration, $action)
            ? [...($configuration ?? []), 'shared_secret' => (string) $secret]
            : $configuration;
    }

    private static function isMissing(?array $configuration, WorkflowAction $action): bool
    {
        $jobClass = $action->model_name;

        return is_string($jobClass)
            && is_a($jobClass, ProcessWebhookJob::class, true)
            && $jobClass::createsWithSharedSecret()
            && blank($configuration['shared_secret'] ?? null);
    }
}
