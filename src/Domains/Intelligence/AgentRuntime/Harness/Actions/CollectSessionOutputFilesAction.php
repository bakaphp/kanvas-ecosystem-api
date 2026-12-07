<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Override;

/**
 * What a browser job produced for the person — a CSV, an export, a PDF — out of its workspace's `out/`,
 * the directory its agent document tells it to write to. Only for browser jobs: in a coding checkout
 * `out/` may be the project's own build output.
 */
class CollectSessionOutputFilesAction extends CollectSessionScreenshotsAction
{
    public const string OUTPUT_DIRECTORY = 'out';

    #[Override]
    protected function directory(): string
    {
        return self::OUTPUT_DIRECTORY;
    }

    #[Override]
    protected function mimeTypes(): array
    {
        return [
            'csv' => 'text/csv',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'json' => 'application/json',
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
            'md' => 'text/markdown',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
        ];
    }

    #[Override]
    protected function maxFiles(): int
    {
        return 20;
    }

    #[Override]
    protected function maxBytes(): int
    {
        return 50 * 1024 * 1024;
    }
}
