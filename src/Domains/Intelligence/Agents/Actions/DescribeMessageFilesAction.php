<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Actions;

use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use Kanvas\Social\Messages\Models\Message;

/**
 * Describes the files of a message that have no description yet and keeps each one under its file's
 * id (`message.attachment_descriptions`), which is what an agent's history shows in place of the file.
 */
class DescribeMessageFilesAction
{
    public function __construct(
        private readonly Message $message,
        private readonly AttachmentDescriptionService $describer,
    ) {
    }

    /**
     * @return array{described: list<string>, failed: list<string>} file names
     */
    public function execute(): array
    {
        $descriptions = $this->descriptionsByFile();
        $described = [];
        $failed = [];

        foreach ($this->message->files()->get() as $file) {
            $url = (string) $file->url;

            if ($url === ''
                || isset($descriptions[$file->getId()])
                || ! AttachmentDescriptionService::isDescribableFile($file)
            ) {
                continue;
            }

            $description = $this->describer->describeUrl($url, (string) $file->name);

            if ($description === '') {
                $failed[] = (string) $file->name;

                continue;
            }

            $descriptions[$file->getId()] = $description;
            $described[] = (string) $file->name;
        }

        if ($described !== []) {
            $this->message->addMessage(['attachment_descriptions' => $descriptions]);
        }

        return ['described' => $described, 'failed' => $failed];
    }

    /**
     * Older messages carry a plain list, which cannot say which file a line is about: their files are
     * described again and the list is replaced.
     *
     * @return array<int, string>
     */
    private function descriptionsByFile(): array
    {
        $stored = $this->message->getMessage()['attachment_descriptions'] ?? [];

        return is_array($stored) && ! array_is_list($stored) ? $stored : [];
    }
}
