<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\Concerns\EditsOneDriveDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveDocumentTypeEnum;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;

class InspectWordDocumentAction
{
    use EditsOneDriveDocument;

    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly ?string $text = null,
        private readonly ?int $table = null
    ) {
    }

    public function execute(): array
    {
        $downloaded = $this->downloadForEdit($this->client, $this->pathOrId, OneDriveDocumentTypeEnum::WORD);

        return ['item' => $downloaded['item']]
            + WordDocument::inspect($downloaded['content'], $this->text, $this->table);
    }
}
