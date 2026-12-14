<?php

declare(strict_types=1);

namespace Tests\Scribe\PdfIngest;

use Kanvas\Intelligence\Agents\Services\AgentProviderService;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestDocumentTypeEnum;
use Kanvas\Scribe\PdfIngest\Services\GeminiPdfClassifierService;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Scribe\PdfIngest\Stubs\ClassifierWithBytes;
use Tests\Scribe\ScribeTestCase;

/**
 * The classifier reads on the document reader (AgentProviderService::documentReadLlm()), with its own time limit.
 */
final class ClassifierProviderTest extends ScribeTestCase
{
    private const string PDF_BYTES = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj\n<<>>\nendobj\n";

    public function test_the_document_is_read_on_the_document_reader_with_the_long_limit(): void
    {
        StructuredRead::fake([
            [
                'document_type' => PdfIngestDocumentTypeEnum::CUSTOMER_PO->value,
                'confidence' => 0.93,
                'reasoning' => 'A purchase order addressed to us.',
                'extracted' => ['po_number' => '3848'],
            ],
        ]);
        $providers = AgentProviderService::documentReadLlm($this->kanvasApp)->providers();
        $provider = array_key_first($providers);

        $result = new ClassifierWithBytes(self::PDF_BYTES)->classify($this->createFilesystemRow());

        $this->assertSame(PdfIngestDocumentTypeEnum::CUSTOMER_PO, $result->document_type);
        $this->assertSame('3848', $result->extracted['po_number']);
        StructuredRead::assertPrompted(
            fn (AgentPrompt $prompt): bool => $prompt->provider()->name() === $provider
                && $prompt->model === $providers[$provider]
                && $prompt->timeout === GeminiPdfClassifierService::DEFAULT_TIMEOUT_SECONDS
        );
    }
}
