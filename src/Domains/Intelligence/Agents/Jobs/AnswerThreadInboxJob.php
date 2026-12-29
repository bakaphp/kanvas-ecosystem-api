<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\AnswerThreadInboxAction;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Kanvas\Intelligence\Agents\Services\AgentThreadInboxService;

/**
 * Answers the messages that arrived while another turn ran on their thread.
 */
class AnswerThreadInboxJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    /** Never retried: a turn's tool calls have real side effects, and a retry would repeat them. */
    public int $tries = 1;

    /**
     * @param class-string<AnswersThreadInbox> $handlerClass
     */
    public function __construct(
        public readonly Apps $app,
        public readonly string $threadId,
        public readonly int $agentId,
        public readonly string $handlerClass,
    ) {
        $this->onQueue('agent-chat');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        $inbox = new AgentThreadInboxService($this->threadId, $this->agentId);
        $inbox->clearCheck();

        if ($inbox->isEmpty()) {
            return;
        }

        new AnswerThreadInboxAction($this->app, $inbox, $this->handlerClass)->execute();
    }
}
