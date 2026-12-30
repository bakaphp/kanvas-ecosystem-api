<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Kanvas\Intelligence\AgentRuntime\SshClient;
use Kanvas\Intelligence\AgentRuntime\Support\AgentFileTypes;
use Override;

/**
 * What a job produced for the person — a CSV, an export, a PDF — out of `.kanvas/out/`, where
 * `.kanvas/send` copies anything the agent hands over. `.kanvas/` is excluded from the diff on both
 * runtimes, so this is safe in a code checkout too, where a bare `out/` may be the project's build
 * output. Each collected file is removed, so the next poll does not deliver it twice.
 */
class CollectSessionOutputFilesAction extends CollectSessionScreenshotsAction
{
    public const string OUTPUT_DIRECTORY = '.kanvas/out';

    #[Override]
    protected function directory(): string
    {
        return self::OUTPUT_DIRECTORY;
    }

    /**
     * A browser job owns a Kanvas workspace; a factory chat works in the app's checkout, which the
     * factory reports back as the session's data path.
     */
    #[Override]
    protected function root(): ?string
    {
        return Str::trimToNull((string) ($this->session->isChat()
            ? $this->session->session_data_path
            : $this->session->workspace_path));
    }

    #[Override]
    protected function collected(SshClient $client, string $remote): void
    {
        $client->exec('rm -f ' . escapeshellarg($remote), 30);
    }

    #[Override]
    protected function mimeTypes(): array
    {
        return AgentFileTypes::MIME_TYPES;
    }

    #[Override]
    protected function maxFiles(): int
    {
        return 20;
    }

    #[Override]
    protected function maxBytes(): int
    {
        return AgentFileTypes::MAX_BYTES;
    }
}
