<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Actions;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * A job that waits for the commit and cannot be queued makes the whole transaction throw, although everything is
 * saved. It is reported here instead, so the caller does not refund or announce the opposite of what happened.
 */
class SaveTogetherAction
{
    private bool $isSaved = false;

    /**
     * @param Closure(): Message $save
     */
    public function __construct(
        private ConnectionInterface $connection,
        private Closure $save,
    ) {
    }

    public function execute(): Message
    {
        $message = null;

        try {
            $this->connection->transaction(function () use (&$message): void {
                // In a transaction of its own, because the callbacks run in the order in which their transactions end.
                $this->connection->transaction(fn () => $this->connection->afterCommit(function (): void {
                    $this->isSaved = true;
                }));
                $message = ($this->save)();
            });
        } catch (Throwable $e) {
            if (! $this->isSaved) {
                throw $e;
            }

            report($e);
        }

        return $message;
    }
}
