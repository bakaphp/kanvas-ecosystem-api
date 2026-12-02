<?php

declare(strict_types=1);

namespace Kanvas\Social\Messages\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Kanvas\Social\Messages\Models\Message;

/**
 * A held draft ends one of two ways, delivered or withdrawn, and the processes that bring those
 * about do not see each other: a worker that listed the draft minutes ago still holds its copy when
 * an agent decides the customer should not be written to. Whoever ends a draft does it through
 * here, one at a time and on the draft as it is stored at that moment.
 */
final class HeldDraft
{
    /** On a draft a withdrawal could not get hold of: whoever gets it next discards it. */
    public const string WITHDRAWN_TAG = 'held-draft-withdrawn';

    /** Longer than a provider is given to answer, so a send in progress is never overtaken. */
    private const int LOCK_SECONDS = 120;
    private const int DELIVERY_WAIT_SECONDS = 30;

    /** A withdrawal outwaits the lock itself: a delivery that died holding it still lets go. */
    private const int WITHDRAWAL_WAIT_SECONDS = self::LOCK_SECONDS + 5;

    /**
     * Sends the draft unless it is no longer one: already delivered, withdrawn, or gone.
     *
     * @param callable(Message): void $send given the message as stored now
     * @param bool $evenIfReleased for a caller that can be asked twice (an approval retried after its
     *                             outcome was lost) and tells for itself whether the message left:
     *                             only a draft that was withdrawn is refused
     *
     * @return bool whether `$send` ran
     *
     * @throws LockTimeoutException when someone else is still settling it after the wait
     */
    public static function deliver(Message $draft, callable $send, bool $evenIfReleased = false): bool
    {
        return self::settle(
            $draft,
            self::DELIVERY_WAIT_SECONDS,
            function (?Message $current) use ($send, $evenIfReleased): bool {
                if ($current === null || (! $current->isLocked() && ! $evenIfReleased)) {
                    return false;
                }

                if ($current->hasTag([self::WITHDRAWN_TAG])) {
                    $current->delete();

                    return false;
                }

                $send($current);

                return true;
            }
        );
    }

    /**
     * Takes the draft back so it cannot go out. Deleted the normal way, so a conversation that showed
     * it as its last message shows the one before it.
     *
     * @return Message|null the message as it is now when it had already left, null otherwise. Null
     *                      does not always mean it is gone: a delivery that could not be waited out
     *                      may still finish, and nothing here can say that it did
     */
    public static function withdraw(Message $draft): ?Message
    {
        try {
            return self::settle($draft, self::WITHDRAWAL_WAIT_SECONDS, function (?Message $current): ?Message {
                if (! $current?->isLocked()) {
                    return $current;
                }

                $current->delete();

                return null;
            });
        } catch (LockTimeoutException) {
            // Not deleted under a send that may be leaving this instant. The intent stays on the
            // draft, so a delivery that never finished cannot be picked up again later.
            $draft->addTag(self::WITHDRAWN_TAG);

            return null;
        }
    }

    /**
     * @template TResult
     *
     * @param callable(Message|null): TResult $settle given the draft as stored now, null once it is gone
     *
     * @return TResult
     */
    private static function settle(Message $draft, int $waitSeconds, callable $settle): mixed
    {
        return Cache::lock('held-draft:' . $draft->getId(), self::LOCK_SECONDS)->block(
            $waitSeconds,
            fn (): mixed => $settle(Message::query()->whereKey($draft->getKey())->first())
        );
    }
}
