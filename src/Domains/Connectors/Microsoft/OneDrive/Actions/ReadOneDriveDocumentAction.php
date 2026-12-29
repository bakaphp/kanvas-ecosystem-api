<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Microsoft\OneDrive\Actions;

use Illuminate\Support\Facades\Cache;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\ExcelDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveDocumentTypeEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;
use Kanvas\Connectors\Microsoft\OneDrive\Support\DriveItem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Filesystem\Services\FileTextExtractor;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AttachmentBudgetService;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;

class ReadOneDriveDocumentAction
{
    public const int PAGE_CHARS = 40000;

    /** Few enough that a dense range fits in one model answer. */
    public const int SCAN_PAGES_PER_CALL = 8;

    private const array PLAIN_TEXT_EXTENSIONS = ['txt', 'csv', 'md'];

    private const array EXTRACTED_EXTENSIONS = ['pdf', 'pptx'];

    private const int MODEL_READING_TTL_SECONDS = 86400;

    private const int FAILED_READING_TTL_SECONDS = 600;

    /**
     * `$agent` turns on reading a scanned PDF or a photo with a model; without it both are refused.
     */
    public function __construct(
        private readonly OneDriveClient $client,
        private readonly string $pathOrId,
        private readonly ?string $sheet = null,
        private readonly ?string $range = null,
        private readonly ?Agent $agent = null,
        private readonly int $offset = 0
    ) {
    }

    public function execute(): array
    {
        $metadata = $this->client->getItem($this->pathOrId);
        $type = OneDriveDocumentTypeEnum::fromFileName($metadata['name']);
        $extension = DriveItem::extension($metadata['name']);
        $isText = in_array($extension, self::PLAIN_TEXT_EXTENSIONS, true);
        $isExtracted = in_array($extension, self::EXTRACTED_EXTENSIONS, true);
        $isImage = DriveItem::isImage($metadata);

        if ($type === null && ! $isText && ! $isExtracted && ! $isImage) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                'Only .docx, .xlsx, .pdf, .pptx, .txt, .csv, .md and image (.jpg, .png, .webp, .heic) files can be read'
            );
        }

        $downloaded = $this->client->download($metadata, match (true) {
            $type !== null => $type->maxDownloadBytes(),
            $extension === 'pptx' => OneDriveClient::MAX_OFFICE_DOWNLOAD_BYTES,
            default => OneDriveClient::MAX_DOWNLOAD_BYTES,
        });
        $item = $downloaded['item'];
        $content = $downloaded['content'];

        if ($type === OneDriveDocumentTypeEnum::EXCEL) {
            return ['item' => $item, 'type' => 'excel'] + ExcelDocument::read($content, $this->sheet, $this->range);
        }

        if ($isImage) {
            return [
                'item' => $item,
                'type' => 'image',
                'text' => $this->describeImage($content, $item['name']),
                'note' => 'A model described this picture. Check any figure or date it quotes against the picture.',
            ];
        }

        // The name only gates the download; the bytes pick the parser, as with every upload.
        $text = match (true) {
            $type === OneDriveDocumentTypeEnum::WORD => WordDocument::readText($content),
            $isExtracted => new FileTextExtractor()->extractFromBytes($content),
            default => mb_scrub($content, 'UTF-8'),
        };

        $head = ['item' => $item, 'type' => $type?->value ?? ($isExtracted ? $extension : 'text')];

        if ($isExtracted && $text === '') {
            return $head + $this->readScan($content);
        }

        return $head + $this->page($text);
    }

    /**
     * @param bool $complete false while `$text` is only the beginning of the document
     */
    private function page(string $text, bool $complete = true): array
    {
        $total = mb_strlen($text);

        if ($this->offset > 0 && $this->offset >= $total) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::REQUEST_FAILED,
                'offset ' . $this->offset . ' is past the end of the document (' . $total . ' characters).'
            );
        }

        $end = min($this->offset + self::PAGE_CHARS, $total);
        $hasMore = $end < $total || ! $complete;

        return [
            'text' => mb_substr($text, $this->offset, self::PAGE_CHARS),
            'offset' => $this->offset,
            'total_length' => $complete ? $total : null,
            'truncated' => $hasMore,
            'next_offset' => $hasMore ? $end : null,
        ];
    }

    /**
     * A scan has no text layer, so the model reads the page images, as it does a PDF attached in chat. It
     * reads a few pages per call and only as far as the offset asked for, so reading on costs only the
     * pages not read yet.
     */
    private function readScan(string $content): array
    {
        $mimeType = FilesystemServices::detectMimeTypeFromBytes($content);

        if ($this->agent === null || AttachmentDescriptionService::nativeKind($mimeType) !== 'pdf') {
            throw $this->unreadable();
        }

        if (strlen($content) > AttachmentBudgetService::MAX_TURN_BYTES) {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::TOO_LARGE,
                'This PDF is a scan of more than ' . intdiv(AttachmentBudgetService::MAX_TURN_BYTES, 1024 * 1024)
                . ' MB, too large to read from its page images. Ask for it split into smaller files.'
            );
        }

        $pages = FileTextExtractor::pdfPageCount($content);
        $lastStart = max(1, $pages);
        $text = '';
        $wasRead = false;

        for ($first = 1; $first <= $lastStart; $first += self::SCAN_PAGES_PER_CALL) {
            $last = min($first + self::SCAN_PAGES_PER_CALL - 1, $lastStart);
            $transcript = $this->transcribePages(
                $content,
                $mimeType,
                $first,
                $last,
                isWhole: $pages <= self::SCAN_PAGES_PER_CALL
            );

            $wasRead = $wasRead || $transcript !== '';
            $text .= ($text === '' ? '' : "\n") . ($transcript !== '' ? $transcript : self::notRead($first, $last));

            if (mb_strlen($text) > $this->offset) {
                break;
            }
        }

        if (! $wasRead && $pages <= self::SCAN_PAGES_PER_CALL) {
            throw $this->unreadable();
        }

        return $this->page($text, complete: $last >= $lastStart) + [
            'pages' => $pages,
            'note' => 'Scanned PDF: this text was read from the page images by a model and may contain '
                . 'recognition errors. Check every figure, date and coordinate against the original.',
        ];
    }

    /**
     * Pages too dense for one model answer are asked for again in halves: the caller moves on to the pages
     * after `$last`, so whatever an answer left out would never be read.
     */
    private function transcribePages(
        string $content,
        string $mimeType,
        int $first,
        int $last,
        bool $isWhole = false
    ): string {
        $transcript = $this->askModelOnce(
            $content,
            'scan:' . $first . '-' . $last,
            fn (AttachmentDescriptionService $model) => $model->transcribeDocument(
                $content,
                $mimeType,
                firstPage: $isWhole ? null : $first,
                lastPage: $isWhole ? null : $last
            )
        );

        if ($first === $last || ! str_ends_with($transcript, AttachmentDescriptionService::TRANSCRIPT_CUT)) {
            return $transcript;
        }

        $middle = intdiv($first + $last, 2);
        $halves = [[$first, $middle], [$middle + 1, $last]];

        return implode("\n", array_map(function (array $half) use ($content, $mimeType) {
            $transcript = $this->transcribePages($content, $mimeType, ...$half);

            return $transcript !== '' ? $transcript : self::notRead(...$half);
        }, $halves));
    }

    private static function notRead(int $first, int $last): string
    {
        return '[Pages ' . $first . ' to ' . $last . ' could not be read]';
    }

    private function describeImage(string $content, string $name): string
    {
        $mimeType = FilesystemServices::detectMimeTypeFromBytes($content);
        $description = $this->agent === null || AttachmentDescriptionService::nativeKind($mimeType) !== 'image'
            ? ''
            : $this->askModelOnce(
                $content,
                'image:' . $name,
                fn (AttachmentDescriptionService $model) => $model->describeBinary($content, $mimeType, $name)
            );

        if ($description === '') {
            throw new OneDriveException(
                OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
                'This picture could not be read: it is damaged, or no model was available to look at it.'
            );
        }

        return $description;
    }

    /**
     * Keyed by the bytes, so a new version of the file is read again and paging through one is not. Also by
     * app, because each app picks its own model and one that fails must not stop another's.
     *
     * @param callable(AttachmentDescriptionService): string $ask
     */
    private function askModelOnce(string $content, string $part, callable $ask): string
    {
        $key = 'onedrive-reading:' . $this->agent->apps_id . ':' . hash('sha256', $content . '|' . $part);
        $cached = Cache::get($key);

        if (is_string($cached)) {
            return $cached;
        }

        $answer = $ask(AttachmentDescriptionService::forConversationFiles($this->agent, allowStructuredText: false));
        Cache::put($key, $answer, $answer === '' ? self::FAILED_READING_TTL_SECONDS : self::MODEL_READING_TTL_SECONDS);

        return $answer;
    }

    private function unreadable(): OneDriveException
    {
        return new OneDriveException(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            'No readable text was found in this file: it has no text layer and could not be read from its '
            . 'page images, or it is damaged.'
        );
    }
}
