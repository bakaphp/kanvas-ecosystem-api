<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Support\Str;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FileColumnReader;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Filesystem\Services\FileTextExtractor;
use Kanvas\Intelligence\Agents\Actions\Chat\RunNeuronChatAction;
use Kanvas\Intelligence\Agents\Contracts\ConversesWithCustomer;
use Kanvas\Intelligence\Agents\Helpers\AttachmentPromptBuilder;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Contracts\BehavesAsKanvasAgent;
use Kanvas\Intelligence\Agents\Support\ModelImage;
use Kanvas\Users\Models\Users;
use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\AudioContent;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Chat\Messages\ContentBlocks\FileContent;
use NeuronAI\Chat\Messages\ContentBlocks\ImageContent;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\AWS\BedrockRuntime;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Mistral\Mistral;
use Throwable;

/**
 * Describes attachments for text-only history and transcribes voice notes for live turns.
 * Uses the agent's provider, with an audio-capable fallback when needed. Raw provider calls
 * carry no agent tools or system prompt.
 */
class AttachmentDescriptionService
{
    /** Ends a transcript the model did not finish. */
    public const string TRANSCRIPT_CUT = '… [truncated: the model stopped before the end of the document]';

    private const int MAX_DESCRIPTION_LENGTH = 600;

    /**
     * Ceiling for a text/CSV attachment embedded inline as a TextContent block. Text files carry no
     * native-multimodal cap the way images do, so a runaway CSV would otherwise blow the context
     * window (and the token bill). Past this we truncate with a marker.
     */
    public const int MAX_TEXT_ATTACHMENT_BYTES = 200_000;

    private const int PREVIEW_CELL_CHARS = 80;

    /**
     * Container key a test binds a fake transcriber to; production resolves it from the agent.
     */
    public const string AUDIO_PROVIDER_BINDING = 'kanvas.agents.audio_provider';

    /**
     * Container key a test binds a fake describer to; production asks AgentProviderService.
     */
    public const string DESCRIPTION_PROVIDER_BINDING = 'kanvas.agents.attachment_description_provider';

    private const array BEDROCK_AUDIO_MODELS = [
        'nova-2-omni',
        'voxtral',
    ];

    public function __construct(
        private readonly AIProviderInterface $provider,
        private readonly bool $allowStructuredText = true,
        private readonly ?AIProviderInterface $audioProvider = null,
    ) {
    }

    /**
     * Whether a provider takes an audio block inline. Anthropic and OpenAI chat drop it on the floor,
     * so a voice note on those is transcribed by the audio provider first.
     */
    public static function providerHearsAudio(AIProviderInterface $provider): bool
    {
        return $provider instanceof Gemini
            || $provider instanceof Mistral
            || ($provider instanceof BedrockRuntime && self::bedrockModelHearsAudio($provider->getModel()));
    }

    /**
     * Bedrock is a catalogue, not a model: Claude and GPT behind it take no audio block.
     */
    private static function bedrockModelHearsAudio(string $model): bool
    {
        return Str::contains($model, self::BEDROCK_AUDIO_MODELS);
    }

    /**
     * Build the describer from an Agent by reusing its configured Neuron provider. Returns null
     * when the agent isn't Neuron-backed (runtime agents describe nothing here).
     */
    public static function forAgent(Agent $agent, Users $user): ?self
    {
        $handlerClass = $agent->type?->handlerClass();

        if ($handlerClass === null) {
            return null;
        }

        $handler = new $handlerClass();

        if (! $handler instanceof BehavesAsKanvasAgent) {
            return null;
        }

        $handler->setConfiguration(agent: $agent, user: $user);

        // Nobody waits on a caption, so a model that is briefly out of capacity hands the attachment to
        // the agent's fallback instead of leaving it undescribed (KANVAS-ECOSYSTEM-70B).
        $chain = new NeuronResponderProviderFallback()->wrap($handler->getProvider(), $agent);

        return self::forHandler($handler, $agent, $chain);
    }

    /**
     * For a caller already holding the configured handler (the chat runner), so the provider is not
     * built a second time just to describe one attachment. Audio is always matched against the
     * handler's own provider: a failover chain says nothing about what its models can hear.
     */
    public static function forHandler(
        BehavesAsKanvasAgent $handler,
        Agent $agent,
        ?AIProviderInterface $chain = null,
    ): self {
        $provider = $handler->getProvider();

        return new self(
            $chain ?? $provider,
            ! $handler instanceof ConversesWithCustomer,
            self::audioProviderFor($agent, $provider),
        );
    }

    /**
     * For a file described when it is saved on a conversation, whoever reads it later: the app's
     * description model, not the model of any one agent. `$allowStructuredText` is true only for a file
     * a person on staff sent; a customer's DOCX or JSON is never inlined (see nativeKind()).
     */
    public static function forConversationFiles(Agent $agent, bool $allowStructuredText): self
    {
        $provider = app()->bound(self::DESCRIPTION_PROVIDER_BINDING)
            ? app(self::DESCRIPTION_PROVIDER_BINDING)
            : AgentProviderService::attachmentDescriptionProvider($agent);

        return new self($provider, $allowStructuredText, self::audioProviderFor($agent, $provider));
    }

    private static function audioProviderFor(Agent $agent, AIProviderInterface $provider): ?AIProviderInterface
    {
        return app()->bound(self::AUDIO_PROVIDER_BINDING)
            ? app(self::AUDIO_PROVIDER_BINDING)
            : AgentProviderService::audioProvider($agent, $provider);
    }

    /**
     * The kind a MIME type rides as, or null when nothing here can carry it (video, archives) and its
     * URL stays in the prompt. Images, audio and PDF ride as binary blocks the model reads natively;
     * everything readable rides as text, DOCX and XLSX included — no content block carries those, so
     * FileTextExtractor turns them into text first.
     *
     * Which formats those are is FileTextExtractor's answer, not a second list here, so this path and
     * the read_file tool cover the same set.
     *
     * `$allowStructuredText` is false on a customer-facing surface: inlining puts bytes a stranger
     * chose straight into the prompt, so a prospect reaches only plain text and CSV. Their
     * JSON/XML/YAML/DOCX rides as a URL instead.
     */
    public static function nativeKind(string $mimeType, bool $allowStructuredText = true): ?string
    {
        $mimeType = self::normalizeMimeType($mimeType);

        return match (true) {
            str_starts_with($mimeType, 'image/') => 'image',
            str_starts_with($mimeType, 'audio/') => 'audio',
            // Ahead of the extractor on purpose: the model reads a PDF natively, better than our text.
            $mimeType === 'application/pdf' => 'pdf',
            self::isPlainText($mimeType) => 'text',
            $allowStructuredText && FileTextExtractor::extensionForMimeType($mimeType) !== null => 'text',
            default => null,
        };
    }

    /** finfo reports CSV/TSV as text/plain, so the text/* family plus the odd CSV label covers it. */
    private static function isPlainText(string $mimeType): bool
    {
        return str_starts_with($mimeType, 'text/')
            || in_array($mimeType, ['application/csv', 'application/x-csv'], true);
    }

    /**
     * A stored `file_type` can carry the charset finfo omits (`text/plain; charset=utf-8`), and
     * casing is not guaranteed either — both reach `nativeKind()`, so normalize before matching.
     */
    private static function normalizeMimeType(string $mimeType): string
    {
        return strtolower(trim(explode(';', $mimeType)[0]));
    }

    /**
     * Wrap raw attachment bytes in the matching Neuron content block, sniffing the MIME type when
     * the caller doesn't already know it. Null means the model can't take this type as a block —
     * its URL is already folded into the prompt text by AttachmentPromptBuilder upstream.
     */
    public static function contentBlockFor(
        string $binary,
        ?string $mimeType = null,
        bool $allowStructuredText = true,
    ): ?ContentBlockInterface {
        if ($binary === '') {
            return null;
        }

        // Normalized here rather than only inside nativeKind(): a stored file_type can carry a charset
        // and arbitrary casing, and it is handed straight to the provider as the block's media type.
        $mimeType = self::normalizeMimeType($mimeType ?? FilesystemServices::detectMimeTypeFromBytes($binary));

        return match (self::nativeKind($mimeType, $allowStructuredText)) {
            'image' => self::imageBlock($binary, $mimeType),
            'audio' => new AudioContent(base64_encode($binary), SourceType::BASE64, $mimeType),
            'pdf' => new FileContent(base64_encode($binary), SourceType::BASE64, $mimeType),
            'text' => self::textBlock($binary, $mimeType),
            default => null,
        };
    }

    /**
     * Null when no model could take it, which leaves its URL in the prompt.
     */
    private static function imageBlock(string $binary, string $mimeType): ?ImageContent
    {
        $image = ModelImage::from($binary, $mimeType);

        if ($image === null) {
            return null;
        }

        return new ImageContent($image->base64(), SourceType::BASE64, $image->mimeType);
    }

    /**
     * Plain text goes in as-is; everything else is run through the extractor first, which is what
     * turns a DOCX or XLSX into something a model can read. Null when extraction yields nothing —
     * a scan, an empty export — so the caller leaves the URL in the prompt rather than an empty block.
     */
    private static function textBlock(string $binary, string $mimeType): ?TextContent
    {
        $text = $binary;

        if (! self::isPlainText($mimeType)) {
            $extension = FileTextExtractor::extensionForMimeType($mimeType);
            $text = $extension === null ? '' : new FileTextExtractor()->extractFrom($binary, $extension);
        }

        if ($text === '') {
            return null;
        }

        // A spreadsheet's preview comes from the workbook, not from the text rendered out of it: that
        // text stops at the extractor's row budget, so its row count would be the budget's, not the file's.
        $preview = ! self::isPlainText($mimeType) && strlen($text) > self::MAX_TEXT_ATTACHMENT_BYTES
            ? self::tablePreview($binary, $mimeType)
            : null;

        return new TextContent($preview ?? self::wrapTextForBlock($text, $mimeType));
    }

    /**
     * Wrap a text/CSV attachment's raw bytes for inline inclusion as a TextContent block, capped so a
     * large file can't blow the context window. Shared by the live-turn runner and the memory describer
     * so both embed text the same way.
     */
    public static function wrapTextForBlock(string $binary, string $mimeType): string
    {
        // The provider request is JSON: one byte that is not UTF-8 (a Windows-1252 export, or a
        // character cut in half by the cap) fails the whole turn, not just this attachment.
        $text = Str::toUtf8($binary);

        if (strlen($text) > self::MAX_TEXT_ATTACHMENT_BYTES) {
            $preview = self::tablePreview($text, $mimeType);

            if ($preview !== null) {
                return $preview;
            }

            $text = mb_strcut($text, 0, self::MAX_TEXT_ATTACHMENT_BYTES, 'UTF-8') . "\n… [truncated]";
        }

        return "Attached file ({$mimeType}):\n\n{$text}";
    }

    /**
     * What a table too long to inline is shown as: its shape and a few rows, with the rest left on the
     * server for a tool to read by filesystem_id. The first 200 KB of a 5,800-row sheet reads like the
     * sheet — the model answers from a quarter of it and nobody can tell — and costs every token of it
     * on every step of the turn. Null when the bytes are not a table; prose keeps its head.
     */
    private static function tablePreview(string $bytes, string $mimeType): ?string
    {
        $preview = new FileColumnReader()->preview($bytes);

        if ($preview === null) {
            return null;
        }

        $cell = fn (string $value): string => Str::limit($value, self::PREVIEW_CELL_CHARS);
        $rows = array_map(
            fn (array $row): string => implode(' | ', array_map($cell, $row)),
            $preview['sample_rows'],
        );

        return sprintf(
            "Attached file (%s) — a table too large to include, so this is a PREVIEW, not the file.\n"
            . "Rows: %d. Columns: %s\n\nFirst %d rows:\n%s\n\n"
            . 'You are seeing %d of %d rows. Do not answer about the file from this preview and do not retype '
            . 'its rows. To use every row, pass this file\'s filesystem_id (in this message\'s attachment marker) '
            . 'and the name of a column to a tool that reads a file column on the server — a bulk lookup, an '
            . 'export, a report filter%s. If you have no such tool, say that you can only see a sample of the file.',
            $mimeType,
            $preview['rows'],
            implode(' | ', array_map($cell, $preview['headers'])),
            count($rows),
            implode("\n", $rows),
            count($rows),
            $preview['rows'],
            $preview['rows'] > FileColumnReader::MAX_ROWS
                ? sprintf(
                    ' (a column is read from files of up to %d rows, so this one has to be split first)',
                    FileColumnReader::MAX_ROWS,
                )
                : '',
        );
    }

    /**
     * The attachment kinds the agent's multimodal model can describe (image / audio / PDF) — the
     * same set this service captions and the runners send natively.
     */
    public static function isDescribableFile(Filesystem $file): bool
    {
        $mediaType = $file->mediaType();

        return $mediaType->isImage() || $mediaType->isAudio() || $mediaType->isDocument();
    }

    /**
     * Describe each URL, preserving order. A failed fetch/describe yields '' for that slot so the
     * result stays index-aligned with the input — callers decide whether to keep the empties.
     *
     * @param list<string> $urls
     * @param list<string> $filenames Optional original filenames, index-aligned with $urls, so the
     *                                description can say WHICH file it is (the URL is often a hash).
     * @return list<string>
     */
    public function describeUrls(array $urls, array $filenames = []): array
    {
        $urls = array_values($urls);
        $filenames = array_values($filenames);

        return array_map(
            fn (string $url, int $i): string => $this->describeUrl($url, $filenames[$i] ?? null),
            $urls,
            array_keys($urls),
        );
    }

    public function describeUrl(string $url, ?string $filename = null): string
    {
        $binary = AttachmentFetchService::fetch($url);

        if ($binary === null || $binary === '') {
            return '';
        }

        return $this->describeBinary($binary, FilesystemServices::detectMimeTypeFromBytes($binary), $filename);
    }

    public function describeBinary(string $binary, string $mimeType, ?string $filename = null): string
    {
        $description = $this->normalize($this->ask($binary, $mimeType));

        if ($description === '') {
            return '';
        }

        // Lead with the type (and filename when known) so the agent can tell an image from a
        // PDF and reference "the file you sent" — e.g. `PDF "receipt.pdf": <summary>`.
        return $this->label($mimeType, $filename) . ': ' . $description;
    }

    /**
     * The words in a voice note, with no label, for a turn whose model cannot listen. Empty when
     * nothing could hear it.
     */
    public function transcribeAudio(string $binary, string $mimeType): string
    {
        return trim($this->ask($binary, $mimeType));
    }

    /**
     * Every word of a document the text extractor found nothing in (a scan), for a tool that hands
     * back the content itself rather than a memory of it. Empty when the model could not read it.
     *
     * A long scan can outrun the model's output limit; the pages it did write are still worth having,
     * so they are kept and marked, never passed off as the whole document. A caller avoids that by asking
     * for a few pages at a time.
     */
    public function transcribeDocument(
        string $binary,
        string $mimeType,
        ?int $firstPage = null,
        ?int $lastPage = null
    ): string {
        $scope = $firstPage === null
            ? 'Transcribe all the text in this document'
            : 'Transcribe all the text on pages ' . $firstPage . ' to ' . $lastPage . ' of this document, and on no '
                . 'other page';
        $reply = $this->reply(
            $binary,
            $mimeType,
            $scope . ', page by page, in reading order. Start each page with '
                . '"# Page N". Write tables as rows with tab-separated cells. Do not summarize, translate or '
                . 'correct anything. Output only the transcription.'
        );
        $text = trim((string) ($reply?->getContent() ?? ''));
        $stopReason = strtolower((string) $reply?->getMetadata('stop_reason'));

        if ($text !== '' && in_array($stopReason, RunNeuronChatAction::OUTPUT_LIMIT_STOP_REASONS, true)) {
            return $text . "\n" . self::TRANSCRIPT_CUT;
        }

        return $text;
    }

    private function ask(string $binary, string $mimeType): string
    {
        return (string) ($this->reply($binary, $mimeType)?->getContent() ?? '');
    }

    private function reply(string $binary, string $mimeType, ?string $prompt = null): ?Message
    {
        try {
            $block = self::contentBlockFor($binary, $mimeType, allowStructuredText: $this->allowStructuredText);

            if ($block === null) {
                return null;
            }

            $provider = $this->providerFor($mimeType);

            if ($provider === null) {
                return null;
            }

            $message = new UserMessage($prompt ?? $this->promptFor($mimeType));
            $message->addContent($block);

            return $provider->chat($message)->message();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function providerFor(string $mimeType): ?AIProviderInterface
    {
        if (self::nativeKind($mimeType) !== 'audio' || self::providerHearsAudio($this->provider)) {
            return $this->provider;
        }

        return $this->audioProvider;
    }

    private function label(string $mimeType, ?string $filename): string
    {
        $kind = match (self::nativeKind($mimeType)) {
            'image' => 'Image',
            'audio' => 'Audio',
            'pdf' => 'PDF',
            'text' => 'File',
            default => 'File',
        };

        $name = $filename !== null ? AttachmentPromptBuilder::safeFileName($filename, '') : '';

        return $name !== '' ? "{$kind} \"{$name}\"" : $kind;
    }

    private function promptFor(string $mimeType): string
    {
        return match (self::nativeKind($mimeType)) {
            'audio' => 'Transcribe this audio for an assistant\'s memory. If it is speech, give the '
                . 'transcript; otherwise describe the sound in one sentence. Output only the text.',
            'pdf' => 'Summarize this document for an assistant\'s memory in 1-3 sentences so it can '
                . 'recall the content later. Capture the title, purpose, and any key figures or names. '
                . 'Output only the summary.',
            'text' => 'Summarize this text/CSV file for an assistant\'s memory in 1-3 sentences so it '
                . 'can recall the content later. Capture what the data is, its columns/structure, and '
                . 'any notable values. Output only the summary.',
            default => 'Describe this image for an assistant\'s memory, so it can use it later when the '
                . 'conversation refers back to it. For a photo, one sentence naming the subject and its '
                . 'condition. For a picture of a document or a screen (a quote, a payment worksheet, a '
                . 'receipt, an ID, a chat), also write out every figure, date, name and term it shows, each '
                . 'with the label it carries. Stay under 500 characters. Output only the description.',
        };
    }

    private function normalize(string $description): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $description) ?? $description);

        if (mb_strlen($clean) > self::MAX_DESCRIPTION_LENGTH) {
            $clean = mb_substr($clean, 0, self::MAX_DESCRIPTION_LENGTH - 1) . '…';
        }

        return $clean;
    }
}
