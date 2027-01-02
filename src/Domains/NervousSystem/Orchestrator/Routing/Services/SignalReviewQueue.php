<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Services;

use Closure;
use Illuminate\Contracts\Queue\Queue as QueueConnection;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Override;

/**
 * Record creators also enqueue work indirectly through model observers. A job's own
 * afterCommit would bind to Social, the innermost transaction, before CRM commits.
 */
final class SignalReviewQueue extends QueueManager
{
    private Collection $pending;
    private QueueManager $original;

    public static function defer(Closure $operation): mixed
    {
        $original = Queue::getFacadeRoot();
        $buffer = new self(app());
        $buffer->original = $original;
        $buffer->pending = collect();
        Queue::swap($buffer);

        try {
            $result = $operation();
        } finally {
            Queue::swap($original);
        }

        foreach ($buffer->pending as $push) {
            DB::connection('intelligence')->afterCommit($push);
        }

        return $result;
    }

    #[Override]
    public function connection($name = null): QueueConnection
    {
        // dispatch_sync explicitly selects sync; a null connection must still wait for commit.
        if ($name === 'sync') {
            return $this->original->connection($name);
        }

        return new class ($this->pending, $name) extends NullQueue {
            public function __construct(private Collection $pending, private ?string $connection)
            {
            }

            #[Override]
            public function push($job, $data = '', $queue = null): void
            {
                $this->pending->push(fn () => Queue::connection($this->connection)->push($job, $data, $queue));
            }

            #[Override]
            public function later(
                $delay,
                $job,
                $data = '',
                $queue = null,
            ): void {
                $this->pending->push(fn () => Queue::connection($this->connection)->later(
                    $delay,
                    $job,
                    $data,
                    $queue,
                ));
            }

            #[Override]
            public function pushRaw($payload, $queue = null, array $options = []): void
            {
                $this->pending->push(fn () => Queue::connection($this->connection)->pushRaw($payload, $queue, $options));
            }
        };
    }
}
