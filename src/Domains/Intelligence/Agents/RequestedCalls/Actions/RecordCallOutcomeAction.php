<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls\Actions;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Intelligence\Agents\RequestedCalls\CallSubjects;
use Kanvas\Intelligence\Notifications\RequestedCallOutcomeNotification;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * How a requested call ended, from the runtime's transcript (answered) or its call status (no
 * answer, busy, failed, voicemail). The request on the person is updated every time; the first end
 * also tells the requester and lets the subject keep it (an invoice note). A voicemail reports both
 * a status and a transcript, and only the first is announced.
 *
 * Best-effort: a missing request or a failed notification never fails the transcript or status
 * that brought it.
 */
class RecordCallOutcomeAction
{
    public const string ANSWERED = 'answered';
    public const string VOICEMAIL = 'voicemail';
    public const string NO_ANSWER = 'no_answer';
    public const string BUSY = 'busy';
    public const string FAILED = 'failed';

    public function __construct(
        private readonly People $people,
        private readonly string $requestRef,
        private readonly string $outcome,
        private readonly ?string $summary = null,
    ) {
    }

    /**
     * @return bool whether the person had this request
     */
    public function execute(): bool
    {
        try {
            // Read and written under the person's lock: a status and a transcript arriving together
            // must not both see the call as still under way.
            $request = new CallRequestLog($this->people)->locked(function (CallRequestLog $log): ?array {
                $request = $log->find($this->requestRef);
                if ($request !== null) {
                    $log->update($this->requestRef, array_filter([
                        'summary' => $this->summary,
                        'ended_at' => now('UTC')->toIso8601String(),
                    ], fn (?string $value): bool => $value !== null), status: $this->outcome);
                }

                return $request;
            });
        } catch (LockTimeoutException $e) {
            report($e);

            return false;
        }

        if ($request === null) {
            return false;
        }

        // Still under way (placing, or placed) means this is the first end: announce it once.
        if (in_array($request['status'] ?? null, [CallRequestLog::PLACING, CallRequestLog::PLACED], true)) {
            $this->announce($request);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $request
     */
    private function announce(array $request): void
    {
        $message = $this->message($request);

        try {
            $subject = CallSubjects::fromReference(
                $request['subject'] ?? null,
                $this->people->app,
                $this->people->company,
            );
            $subject?->recordOutcome($message);
        } catch (Throwable $e) {
            report($e);
        }

        $requester = Users::find((int) ($request['requested_by'] ?? 0));
        if ($requester === null) {
            return;
        }

        try {
            $requester->notify(new RequestedCallOutcomeNotification($this->people, [
                'app' => $this->people->app,
                'company' => $this->people->company,
                'message' => $message,
                'request_ref' => $this->requestRef,
                'outcome' => $this->outcome,
            ]));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param array<string, mixed> $request
     */
    private function message(array $request): string
    {
        $name = $this->people->getDisplayName();
        $headline = match ($this->outcome) {
            self::ANSWERED => "Call with {$name} finished.",
            self::VOICEMAIL => "{$name} didn't pick up; a voicemail was left.",
            self::NO_ANSWER => "{$name} didn't answer the call.",
            self::BUSY => "{$name}'s line was busy.",
            default => "The call to {$name} couldn't be completed.",
        };
        $reason = (string) ($request['reason'] ?? '');

        return trim(implode(' ', array_filter([
            $headline,
            $reason !== '' ? "Reason: {$reason}." : null,
            $this->summary,
        ])));
    }
}
