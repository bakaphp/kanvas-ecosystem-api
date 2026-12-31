<?php

declare(strict_types=1);

namespace Kanvas\Apps\Support;

/**
 * The arguments of a mutation as they may be kept: what was acted on is readable, everything else is
 * only known to have been sent. Listing what is safe means a new secret argument is hidden by default.
 */
final class LoggableArguments
{
    public const string HIDDEN = '[hidden]';

    private const string READABLE = '/^(id|uuid|key|name|email|app|role|permission|systemModule|template_name|amount)$'
        . '|^is_\w+$|_(id|ids|uuid)$|[a-z]Ids?$/';

    private const int MAX_ITEMS = 50;
    private const int MAX_LENGTH = 191;

    /**
     * @param array<string, mixed> $arguments
     * @param array<int, string>   $inputs    the arguments with fields of their own; a free-form one is not opened
     *
     * @return array<string, mixed>
     */
    public static function from(array $arguments, array $inputs = []): array
    {
        $kept = [];

        foreach ($arguments as $name => $value) {
            // Only one level is opened: a setting's value can hold anything.
            $kept[$name] = in_array($name, $inputs, true) && is_array($value)
                ? self::fields($value)
                : self::value((string) $name, $value);
        }

        return $kept;
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return array<array-key, mixed>
     */
    private static function fields(array $fields): array
    {
        $fields = array_slice($fields, 0, self::MAX_ITEMS, true);

        return array_combine(
            array_keys($fields),
            array_map(
                fn (int|string $name, mixed $value): mixed => self::value((string) $name, $value),
                array_keys($fields),
                $fields
            )
        );
    }

    private static function value(string $name, mixed $value): mixed
    {
        if (! preg_match(self::READABLE, $name)) {
            return self::HIDDEN;
        }

        if (is_array($value) && array_is_list($value)) {
            return array_map(self::scalar(...), array_slice($value, 0, self::MAX_ITEMS));
        }

        return self::scalar($value);
    }

    private static function scalar(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => mb_substr($value, 0, self::MAX_LENGTH),
            is_scalar($value), $value === null => $value,
            default => self::HIDDEN,
        };
    }
}
