<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\AgentRuntime\Harness\Concerns\PostsSessionActivity;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * Hands the person whatever the agent dropped in `.kanvas/out/` — as it is produced, not only when the
 * job ends: the collector removes each file, so one message carries one batch and a later poll sends the
 * next. Posted into the conversation the job runs in, as the agent, with the files attached.
 *
 * Only where a person is waiting ({@see appliesTo()}): a coding job or a factory task run reports to an
 * agent, and keeps its files for finalize.
 */
class DeliverSessionFilesAction
{
    use PostsSessionActivity;

    public function __construct(
        private readonly AgentTaskSession $session,
    ) {
    }

    public static function appliesTo(AgentTaskSession $session): bool
    {
        return $session->isAttended() || ($session->isChat() && ! $session->isTaskRun());
    }

    /**
     * @return list<Filesystem>
     */
    public function execute(): array
    {
        $files = $this->collector()->execute();

        if ($files === []) {
            return [];
        }

        $message = $this->postToChat($this->session, ltrim($this->fileLines('📎 Files', $files)));
        $this->attachFiles($message, $files, 'output');

        return $files;
    }

    protected function collector(): CollectSessionOutputFilesAction
    {
        return new CollectSessionOutputFilesAction($this->session);
    }
}
