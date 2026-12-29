<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Kanvas\Connectors\Microsoft\OneDrive\Actions\Concerns\EditsOneDriveDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;

class EditWordDocumentAction
{
    use EditsOneDriveDocument;

    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly array $replacements,
        private readonly array $appendParagraphs,
        private readonly array $insertions = [],
        private readonly array $expectedMatches = []
    ) {
    }

    public function execute(): array
    {
        if ($this->replacements === [] && $this->appendParagraphs === [] && $this->insertions === []) {
            throw new OneDriveException(OneDriveErrorReasonEnum::REQUEST_FAILED, 'Nothing to change');
        }

        $replaced = [];
        $item = $this->editWord($this->client, $this->pathOrId, function (string $bytes) use (&$replaced) {
            if ($this->replacements !== []) {
                ['bytes' => $bytes, 'replaced' => $replaced] = WordDocument::replaceText(
                    $bytes,
                    $this->replacements,
                    $this->expectedMatches
                );
            }

            if ($this->insertions !== []) {
                $bytes = WordDocument::insertParagraphs($bytes, $this->insertions);
            }

            return $this->appendParagraphs === []
                ? $bytes
                : WordDocument::appendParagraphs($bytes, $this->appendParagraphs);
        });

        return ['item' => $item, 'replaced' => $replaced];
    }
}
