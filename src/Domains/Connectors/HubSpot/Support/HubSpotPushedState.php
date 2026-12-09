<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;

/**
 * What HubSpot last holds for a record, as Kanvas would write it. A push sends only what differs from
 * it, so a lead saved twenty times by an agent costs no HubSpot call until a synced field changes; an
 * inbound sync records it too, so what HubSpot just sent is never sent back.
 */
final class HubSpotPushedState
{
    /**
     * @return array<string, mixed>
     */
    public static function read(Model $model, CustomFieldEnum $field): array
    {
        $value = $model->get($field->value);
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function write(Model $model, CustomFieldEnum $field, array $state): void
    {
        $model->set($field->value, json_encode($state));
    }

    /**
     * @param array<string, string> $current
     * @param array<string, mixed> $previous
     * @param (callable(string, string, string): bool)|null $same how a property's two values compare; exact by default
     * @return array<string, string>
     */
    public static function changed(array $current, array $previous, ?callable $same = null): array
    {
        $same ??= fn (string $name, string $a, string $b): bool => $a === $b;

        return array_filter(
            $current,
            fn (string $value, string $name): bool => ! array_key_exists($name, $previous)
                || ! $same($name, (string) $previous[$name], $value),
            ARRAY_FILTER_USE_BOTH
        );
    }
}
