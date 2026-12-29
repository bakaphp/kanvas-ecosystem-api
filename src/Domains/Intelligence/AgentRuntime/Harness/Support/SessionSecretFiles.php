<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentCodingRepositorySecret;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * The secret files a run may hold: the repository's current ones, and the ones written into its checkout when it
 * started, which an admin may have changed or removed since. Kept encrypted, longer than a checkout lives.
 */
final class SessionSecretFiles
{
    private const int KEEP_DAYS = 14;

    /**
     * @param array<string, string> $files relative path => content
     */
    public static function remember(AgentTaskSession $session, array $files): void
    {
        if ($files !== []) {
            Cache::put(self::key($session), Crypt::encrypt($files), now()->addDays(self::KEEP_DAYS));
        }
    }

    /**
     * @return list<string>
     */
    public static function paths(AgentTaskSession $session): array
    {
        return array_values(array_unique([
            ...array_keys(self::current($session)),
            ...array_keys(self::given($session)),
        ]));
    }

    /**
     * @return list<string>
     */
    public static function contents(AgentTaskSession $session): array
    {
        return [...array_values(self::current($session)), ...array_values(self::given($session))];
    }

    /**
     * @return array<string, string>
     */
    private static function current(AgentTaskSession $session): array
    {
        return $session->agent !== null
            ? AgentCodingRepositorySecret::filesFor($session->agent, $session->repo_slug)
            : [];
    }

    /**
     * @return array<string, string>
     */
    private static function given(AgentTaskSession $session): array
    {
        $kept = Cache::get(self::key($session));

        try {
            return is_string($kept) ? (array) Crypt::decrypt($kept) : [];
        } catch (DecryptException $e) {
            report($e);

            return [];
        }
    }

    private static function key(AgentTaskSession $session): string
    {
        return 'harness:secret-files:' . $session->getId();
    }
}
