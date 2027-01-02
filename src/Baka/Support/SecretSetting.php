<?php

declare(strict_types=1);

namespace Baka\Support;

/**
 * Tells a credential from an ordinary setting, by its name or by the names inside its value.
 * A name that says `public` or `publishable` is never one.
 */
final class SecretSetting
{
    private const string ALWAYS = '/(^|_)(secret|password|passwd|passphrase|token|credentials?|private_key'
        . '|service_account|signing_key|secret_key|encryption_key|access_key|session_cookies?)(_|$)/';

    private const string API_KEY = '/(^|_)api_key(_|$)/';

    /** Also what a browser key is called (maps, analytics), so one marked public is served. */
    private const string UNLESS_PUBLIC = '/(^|_)api_key(_|$)|_(key|cert|pin|pin_hash|auth\d?)$/';

    /** About a credential, not one: when it expires, where it is requested, the "reset password" page. */
    private const string DESCRIBES_ONE = '/(^|_)(public|publishable)(_|$)|_(at|url|uri|endpoint|path|name|email)$'
        . '|(^|_)(reset|forgot|change)_password(_|$)/';

    public static function isHidden(string $name, mixed $value, bool $isPublic): bool
    {
        return self::isCredential($name, $value)
            || (! $isPublic && self::matches(self::UNLESS_PUBLIC, $name, $value));
    }

    /**
     * May never be public, whoever asks for it.
     */
    public static function isCredential(string $name, mixed $value): bool
    {
        return self::matches(self::ALWAYS, $name, $value);
    }

    /**
     * For a record's own custom fields, by name alone: they also hold forms and payloads, which are not
     * hidden whole for a field inside them.
     */
    public static function isCredentialField(string $name, mixed $value): bool
    {
        $value = is_array($value) && $value !== [] ? 'filled' : $value;

        return self::isCredential($name, $value) || self::matches(self::API_KEY, $name, $value);
    }

    private static function matches(string $pattern, string $name, mixed $value): bool
    {
        if (self::isSwitch($value)) {
            return false;
        }

        $name = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(self::splitCamelCase($name))), '_');

        if (preg_match($pattern, $name) && ! preg_match(self::DESCRIBES_ONE, $name)) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $field => $fieldValue) {
            if (self::matches($pattern, (string) $field, $fieldValue)) {
                return true;
            }
        }

        return false;
    }

    private static function splitCamelCase(string $name): string
    {
        return (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name);
    }

    /**
     * `shopify-use-access-token` = 1 names a credential but only turns something on.
     */
    private static function isSwitch(mixed $value): bool
    {
        return $value === null
            || is_bool($value)
            || $value === []
            || in_array(strtolower(is_scalar($value) ? (string) $value : '-'), ['', '0', '1', 'true', 'false'], true);
    }
}
