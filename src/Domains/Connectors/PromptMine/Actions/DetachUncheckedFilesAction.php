<?php

declare(strict_types=1);

namespace Kanvas\Connectors\PromptMine\Actions;

use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Social\Messages\Models\Message;

/**
 * The owner can attach another picture while the result is made. It would be published with the post, and
 * nobody checked it.
 */
class DetachUncheckedFilesAction
{
    /**
     * @param array<int, int> $checkedFileIds
     */
    public function __construct(
        private Message $message,
        private array $checkedFileIds,
    ) {
    }

    public function execute(): void
    {
        $this->message->getFiles()
            ->whereNotIn('filesystem_id', $this->checkedFileIds)
            ->each(fn (FilesystemEntities $file): ?bool => $file->delete());
    }
}
