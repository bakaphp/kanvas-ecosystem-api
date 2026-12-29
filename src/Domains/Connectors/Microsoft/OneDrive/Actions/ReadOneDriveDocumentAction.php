<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Kanvas\Connectors\Microsoft\OneDrive\Documents\ExcelDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveDocumentTypeEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Filesystem\Services\FileTextExtractor;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AttachmentBudgetService;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;

class ReadOneDriveDocumentAction
{
    public const int MAX_TEXT_CHARS = 20000;

    private const array PLAIN_TEXT_EXTENSIONS = ['txt', 'csv', 'md'];

    private const array EXTRACTED_EXTENSIONS = ['pdf', 'pptx'];

    /**
     * `$agent` turns on reading a scanned PDF with a model; without it a scan is refused.
     */
    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly ?string $sheet = null,
        private readonly ?string $range = null,
        private readonly ?Agent $agent = null
    ) {
    }

    public function execute(): array
    {
        $metadata = $this->client->getItem($this->pathOrId);
        $type = OneDriveDocumentTypeEnum::fromFileName($metadata['name']);
        $extension = strtolower(pathinfo($metadata['name'], PATHINFO_EXTENSION));
        $isText = in_array($extension, self::PLAIN_TEXT_EXTENSIONS, true);
        $isExtracted = in_array($extension, self::EXTRACTED_EXTENSIONS, true);

        if ($type === null && ! $isText && ! $isExtracted) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                'Only .docx, .xlsx, .pdf, .pptx, .txt, .csv and .md files can be read'
            );
        }

        $downloaded = $this->client->download($metadata);
        $item = $downloaded['item'];
        $content = $downloaded['content'];

        if ($type === OneDriveDocumentTypeEnum::EXCEL) {
            return ['item' => $item, 'type' => 'excel'] + ExcelDocument::read($content, $this->sheet, $this->range);
        }

        // The name only gates the download; the bytes pick the parser, as with every upload.
        $text = match (true) {
            $type === OneDriveDocumentTypeEnum::WORD => WordDocument::readText($content),
            $isExtracted => new FileTextExtractor()->extractFromBytes($content),
            default => mb_scrub($content, 'UTF-8'),
        };

        $transcribed = false;

        if ($isExtracted && $text === '') {
            $text = $this->transcribeScan($content);

            if ($text === '') {
                throw new OneDriveException(
                    OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                    'No readable text was found in this file: it has no text layer and could not be read from its '
                    . 'page images, or it is damaged.'
                );
            }

            $transcribed = true;
        }

        $truncated = mb_strlen($text) > self::MAX_TEXT_CHARS;

        return [
            'item' => $item,
            'type' => $type?->value ?? ($isExtracted ? $extension : 'text'),
            'text' => $truncated ? mb_substr($text, 0, self::MAX_TEXT_CHARS) : $text,
            'truncated' => $truncated,
            ...($transcribed ? [
                'note' => 'Scanned PDF: this text was read from the page images by a model and may contain '
                    . 'recognition errors.',
            ] : []),
        ];
    }

    /**
     * A scan has no text layer, so the model reads the page images, as it does a PDF attached in chat.
     * Capped at the size chat lets one turn send, so a large scan is refused rather than a 400 from the provider.
     */
    private function transcribeScan(string $content): string
    {
        $mimeType = FilesystemServices::detectMimeTypeFromBytes($content);

        if (
            $this->agent === null
            || AttachmentDescriptionService::nativeKind($mimeType) !== 'pdf'
            || strlen($content) > AttachmentBudgetService::MAX_TURN_BYTES
        ) {
            return '';
        }

        return AttachmentDescriptionService::forConversationFiles($this->agent, allowStructuredText: false)
            ->transcribeDocument($content, $mimeType);
    }
}
