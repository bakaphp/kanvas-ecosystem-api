<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\DataTransferObject;

use Kanvas\Filesystem\Models\Filesystem;

/**
 * What a person asked in one turn, whether they wrote it in one message or in several.
 */
final readonly class InboundPrompt
{
    /**
     * @param list<string> $images
     * @param list<string> $documents
     * @param list<Filesystem> $attachments
     * @param list<string> $requestIds
     */
    public function __construct(
        public string $text,
        public array $images = [],
        public array $documents = [],
        public array $attachments = [],
        public array $requestIds = [],
    ) {
    }

    public static function merge(self ...$prompts): self
    {
        return new self(
            text: implode("\n\n", array_filter(array_column($prompts, 'text'), 'strlen')),
            images: array_values(array_unique(array_merge(...array_column($prompts, 'images')))),
            documents: array_values(array_unique(array_merge(...array_column($prompts, 'documents')))),
            attachments: array_merge(...array_column($prompts, 'attachments')),
            requestIds: array_merge(...array_column($prompts, 'requestIds')),
        );
    }

    /**
     * @return list<string>
     */
    public function media(): array
    {
        return [...$this->images, ...$this->documents];
    }

    public function isEmpty(): bool
    {
        return trim($this->text) === '' && $this->media() === [];
    }
}
