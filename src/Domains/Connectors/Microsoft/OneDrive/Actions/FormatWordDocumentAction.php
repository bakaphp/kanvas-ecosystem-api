<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\Concerns\EditsOneDriveDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;

class FormatWordDocumentAction
{
    use EditsOneDriveDocument;

    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly array $changes
    ) {
    }

    public function execute(): array
    {
        return ['item' => $this->editWord(
            $this->client,
            $this->pathOrId,
            fn (string $bytes) => WordDocument::format($bytes, $this->changes)
        )];
    }
}
