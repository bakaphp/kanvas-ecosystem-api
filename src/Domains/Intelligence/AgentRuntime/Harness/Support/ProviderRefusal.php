<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

/**
 * A run the model provider stopped with its own content filter. Nothing is wrong with the work: the provider
 * declined to answer it, and the same work often passes on a second try. Whether to try again is the
 * person's call, made from what the step is for, so the run blocks with a reason that says exactly that
 * and the orchestrator recommends and asks instead of retrying, skipping or rewording on its own.
 */
final class ProviderRefusal
{
    public const string REASON = 'The model provider refused to answer this run';

    public const string ASK = 'This step was stopped by the model provider\'s content filter, not by a fault in '
        . 'the work. In one message, tell the person what the step is for, how far it got (its last report), '
        . 'and that the provider\'s filter stopped it. Then recommend one, judging from what they asked for: '
        . 'continue it, when the step is still needed (it resumes from its saved work, and a filter often lets '
        . 'the same work through on a second try), or skip it, when what it does is already done or not '
        . 'needed for what they asked. Ask them: continue or skip? Do neither until they answer, and never '
        . 'reword the work to get past the filter. On "continue", update_nervous_system_task_status with '
        . 'status=pending on the blocked step; on "skip", status=skipped.';

    public static function in(?string $error): bool
    {
        return preg_match('/content[-_ ]?filter|inappropriate content/i', (string) $error) === 1;
    }

    public static function reason(string $error): string
    {
        return self::REASON . ' (' . trim($error) . '). Nothing is wrong with the work itself: the person '
            . 'decides whether to continue it from its saved work or skip it.';
    }

    public static function blocked(?string $reason): bool
    {
        return str_contains((string) $reason, self::REASON);
    }
}
