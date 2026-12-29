<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\Concerns\EditsOneDriveDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;

class EditWordTableAction
{
    use EditsOneDriveDocument;

    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly int $table,
        private readonly array $cells,
        private readonly array $newRows,
        private readonly ?int $afterRow = null
    ) {
    }

    public function execute(): array
    {
        return ['item' => $this->editWord(
            $this->client,
            $this->pathOrId,
            fn (string $bytes) => WordDocument::editTable(
                $bytes,
                $this->table,
                $this->cells,
                $this->newRows,
                $this->afterRow
            )
        )];
    }
}
