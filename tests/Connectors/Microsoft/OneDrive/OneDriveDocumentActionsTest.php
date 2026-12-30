<?php

declare(strict_types=1);

namespace Tests\Connectors\Microsoft\OneDrive;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Microsoft\OneDrive\Actions\CreateOneDriveDocumentAction;
use Kanvas\Connectors\Microsoft\OneDrive\Actions\EditExcelDocumentAction;
use Kanvas\Connectors\Microsoft\OneDrive\Actions\EditWordDocumentAction;
use Kanvas\Connectors\Microsoft\OneDrive\Actions\PlaceWordImagesAction;
use Kanvas\Connectors\Microsoft\OneDrive\Actions\ReadOneDriveDocumentAction;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\ExcelDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveDocumentTypeEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Enums\OneDriveErrorReasonEnum;
use Kanvas\Connectors\Microsoft\OneDrive\Exceptions\OneDriveException;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Services\AttachmentBudgetService;
use Kanvas\Intelligence\Agents\Services\AttachmentDescriptionService;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ContentBlocks\FileContent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Stubs\Intelligence\FakeNeuronProvider;
use Tests\TestCase;
use Tests\Traits\BuildsDocumentFixtures;

class OneDriveDocumentActionsTest extends TestCase
{
    use BuildsDocumentFixtures;

    /**
     * The model's reading is kept by the file's bytes, and these tests reuse the same bytes with other answers.
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Cache::setDefaultDriver('array');
        Cache::flush();
    }

    private function client(): OneDriveClient
    {
        return new OneDriveClient('token');
    }

    private function meta(string $name, string $etag = '"e1"'): array
    {
        return ['id' => 'I1', 'name' => $name, 'size' => 100, 'eTag' => $etag];
    }

    private function fakeFile(string $name, string $content): void
    {
        Http::fake([
            '*/me/drive/items/I1/content' => Http::response($content, 200),
            '*' => Http::response($this->meta($name), 200),
        ]);
    }

    private function assertReason(OneDriveErrorReasonEnum $expected, callable $call): void
    {
        try {
            $call();
        } catch (OneDriveException $e) {
            $this->assertSame($expected, $e->reason);

            return;
        }

        $this->fail('OneDriveException was not thrown');
    }

    public function test_read_word_returns_text(): void
    {
        $this->fakeFile('a.docx', WordDocument::create(['Hola mundo']));

        $result = new ReadOneDriveDocumentAction($this->client(), '/a.docx')->execute();

        $this->assertSame('word', $result['type']);
        $this->assertStringContainsString('Hola mundo', $result['text']);
        $this->assertFalse($result['truncated']);
    }

    public function test_read_excel_returns_rows(): void
    {
        $this->fakeFile('a.xlsx', ExcelDocument::create([['Mes', 'Total'], ['Enero', 100]]));

        $result = new ReadOneDriveDocumentAction($this->client(), '/a.xlsx')->execute();

        $this->assertSame('excel', $result['type']);
        $this->assertSame('Enero', $result['rows'][1][0]);
    }

    public function test_read_text_file_returns_content(): void
    {
        $this->fakeFile('n.txt', str_repeat('é', ReadOneDriveDocumentAction::PAGE_CHARS) . 'final');

        $first = new ReadOneDriveDocumentAction($this->client(), '/n.txt')->execute();
        $rest = new ReadOneDriveDocumentAction($this->client(), '/n.txt', offset: $first['next_offset'])->execute();

        $this->assertSame('text', $first['type']);
        $this->assertSame(ReadOneDriveDocumentAction::PAGE_CHARS, mb_strlen($first['text']));
        $this->assertTrue($first['truncated']);
        $this->assertSame('final', $rest['text']);
        $this->assertFalse($rest['truncated']);
        $this->assertNull($rest['next_offset']);
    }

    public function test_an_offset_past_the_end_is_an_error_not_an_empty_document(): void
    {
        $this->fakeFile('n.txt', 'corto');

        $this->assertReason(
            OneDriveErrorReasonEnum::REQUEST_FAILED,
            fn () => new ReadOneDriveDocumentAction($this->client(), '/n.txt', offset: 5)->execute()
        );
    }

    public function test_a_long_scan_is_read_a_few_pages_at_a_time_and_never_twice(): void
    {
        $this->fakeFile('scan.pdf', self::blankPdf(pages: 10));
        $provider = new class ('texto') extends FakeNeuronProvider {
            public array $prompts = [];

            public function chat(Message ...$messages): ProviderResponse
            {
                $this->prompts[] = (string) $messages[0]->getContent();

                return parent::chat(...$messages);
            }
        };
        $this->fakeDescriber($provider);
        $read = fn (int $offset) => new ReadOneDriveDocumentAction(
            $this->client(),
            '/scan.pdf',
            agent: new Agent(),
            offset: $offset
        )->execute();

        $first = $read(0);
        $second = $read($first['next_offset']);
        $read(0);

        $this->assertSame('texto', $first['text']);
        $this->assertTrue($first['truncated']);
        $this->assertNull($first['total_length']);
        $this->assertSame(10, $first['pages']);
        $this->assertSame("\ntexto", $second['text']);
        $this->assertFalse($second['truncated']);
        $this->assertCount(2, $provider->prompts);
        $this->assertStringContainsString('pages 1 to 8', $provider->prompts[0]);
        $this->assertStringContainsString('pages 9 to 10', $provider->prompts[1]);
    }

    public function test_pages_too_dense_for_one_answer_are_read_in_halves(): void
    {
        $this->fakeFile('scan.pdf', self::blankPdf(pages: 10));
        $this->fakeDescriber(new class () extends FakeNeuronProvider {
            public function chat(Message ...$messages): ProviderResponse
            {
                preg_match('/pages (\d+) to (\d+)/', (string) $messages[0]->getContent(), $range);
                $answer = new AssistantMessage('p' . $range[1] . '-' . $range[2]);

                if ($range[2] - $range[1] >= 4) {
                    $answer->setStopReason('MAX_TOKENS');
                }

                return $this->respond($answer);
            }
        });

        $result = new ReadOneDriveDocumentAction($this->client(), '/scan.pdf', agent: new Agent())->execute();

        $this->assertSame("p1-4\np5-8", $result['text']);
        $this->assertTrue($result['truncated']);
    }

    public function test_one_app_failing_to_read_a_scan_does_not_stop_another(): void
    {
        $this->fakeFile('scan.pdf', self::blankPdf(pages: 1));
        $read = function (int $app) {
            $agent = new Agent();
            $agent->apps_id = $app;

            return new ReadOneDriveDocumentAction($this->client(), '/scan.pdf', agent: $agent)->execute();
        };
        $this->fakeDescriber('');
        $this->assertReason(OneDriveErrorReasonEnum::UNSUPPORTED_TYPE, fn () => $read(1));
        $this->fakeDescriber('texto');

        $this->assertSame('texto', $read(2)['text']);
    }

    public function test_a_photo_is_described_by_the_model(): void
    {
        $this->fakeFile('tanque.jpg', self::jpegBytes());
        $this->fakeDescriber('Un tanque de combustible.');

        $result = new ReadOneDriveDocumentAction($this->client(), '/tanque.jpg', agent: new Agent())->execute();

        $this->assertSame('image', $result['type']);
        $this->assertStringContainsString('Un tanque de combustible.', $result['text']);
    }

    public function test_photos_are_placed_in_the_document_in_one_save(): void
    {
        Http::fake([
            '*/me/drive/items/P1/content' => Http::response(self::jpegBytes(), 200),
            '*/me/drive/root:/foto.jpg:' => Http::response(['id' => 'P1', 'name' => 'foto.jpg', 'size' => 10], 200),
            '*/me/drive/items/I1/content' => fn (Request $request) => $request->method() === 'PUT'
                ? Http::response($this->meta('a.docx', '"e2"'), 200)
                : Http::response(WordDocument::create(['Tanque soterrado']), 200),
            '*' => Http::response($this->meta('a.docx'), 200),
        ]);

        $result = new PlaceWordImagesAction($this->client(), '/a.docx', [
            ['image' => '/foto.jpg', 'after' => 'Tanque soterrado', 'caption' => 'Foto 1'],
            ['image' => '/foto.jpg', 'after' => 'Tanque soterrado', 'caption' => 'Foto 2'],
        ])->execute();

        $this->assertSame(2, $result['images_placed']);
        $puts = Http::recorded(fn (Request $request) => $request->method() === 'PUT');
        $this->assertCount(1, $puts);
        $this->assertSame(
            "Tanque soterrado\n\nFoto 1\n\nFoto 2",
            WordDocument::readText($puts->first()[0]->body())
        );
    }

    public function test_a_file_that_is_not_a_picture_is_not_placed(): void
    {
        Http::fake(['*' => Http::response($this->meta('nota.pdf'), 200)]);

        $this->assertReason(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            fn () => new PlaceWordImagesAction(
                $this->client(),
                '/a.docx',
                [['image' => '/nota.pdf', 'after' => 'x']]
            )->execute()
        );
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
    }

    private static function jpegBytes(): string
    {
        $image = imagecreatetruecolor(40, 20);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private static function blankPdf(int $pages): string
    {
        $kids = implode(' ', array_map(fn (int $page) => ($page + 2) . ' 0 R', range(1, $pages)));
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', "<< /Type /Pages /Kids [{$kids}] /Count {$pages} >>"];
        $objects = array_pad($objects, $pages + 2, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>');
        $pdf = "%PDF-1.4\n";
        $offsets = '';

        foreach ($objects as $index => $object) {
            $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1) . " 0 obj\n{$object}\nendobj\n";
        }

        $size = count($objects) + 1;

        return $pdf . "xref\n0 {$size}\n0000000000 65535 f \n{$offsets}trailer << /Size {$size} /Root 1 0 R >>\n"
            . "startxref\n" . strlen($pdf) . "\n%%EOF";
    }

    public function test_read_pdf_returns_text(): void
    {
        $this->fakeFile('contrato.pdf', $this->pdfBytes('Contrato de servicio'));

        $result = new ReadOneDriveDocumentAction($this->client(), '/contrato.pdf')->execute();

        $this->assertSame('pdf', $result['type']);
        $this->assertStringContainsString('Contrato de servicio', $result['text']);
    }

    public function test_read_powerpoint_returns_slide_text(): void
    {
        $this->fakeFile('deck.pptx', $this->pptxBytes([1 => ['Agenda'], 2 => ['Resultados']]));

        $result = new ReadOneDriveDocumentAction($this->client(), '/deck.pptx')->execute();

        $this->assertSame('pptx', $result['type']);
        $this->assertSame("# Slide 1\nAgenda\n# Slide 2\nResultados", $result['text']);
    }

    #[DataProvider('unreadablePdfs')]
    public function test_a_pdf_with_no_text_says_so_instead_of_returning_nothing(string $bytes): void
    {
        $this->fakeFile('scan.pdf', $bytes);

        $this->assertReason(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            fn () => new ReadOneDriveDocumentAction($this->client(), '/scan.pdf')->execute()
        );
    }

    public static function unreadablePdfs(): array
    {
        return [
            'damaged' => ['%PDF-1.4 truncated before any xref'],
            'no text layer' => [self::pdfBytes('')],
        ];
    }

    public function test_a_scanned_pdf_is_read_by_the_model_from_its_page_images(): void
    {
        $this->fakeFile('scan.pdf', self::pdfBytes(''));
        $this->fakeDescriber("# Page 1\nFactura 0042");

        $result = new ReadOneDriveDocumentAction($this->client(), '/scan.pdf', agent: new Agent())->execute();

        $this->assertSame("# Page 1\nFactura 0042", $result['text']);
        $this->assertStringContainsString('page images', $result['note']);

        $blocks = FakeNeuronProvider::$lastMessages[0]->getContentBlocks();
        $file = collect($blocks)->first(fn ($block) => $block instanceof FileContent);
        $this->assertSame('application/pdf', $file?->mediaType);
    }

    public function test_a_scan_the_model_cannot_read_is_still_an_error(): void
    {
        $this->fakeFile('scan.pdf', self::pdfBytes(''));
        $this->fakeDescriber('');

        $this->assertReason(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            fn () => new ReadOneDriveDocumentAction($this->client(), '/scan.pdf', agent: new Agent())->execute()
        );
    }

    public function test_a_scan_past_the_turn_budget_never_reaches_the_model(): void
    {
        $this->fakeFile('scan.pdf', self::pdfBytes('') . str_repeat(' ', AttachmentBudgetService::MAX_TURN_BYTES));
        FakeNeuronProvider::$lastMessages = [];
        $this->fakeDescriber('should not be asked');

        $this->assertReason(
            OneDriveErrorReasonEnum::TOO_LARGE,
            fn () => new ReadOneDriveDocumentAction($this->client(), '/scan.pdf', agent: new Agent())->execute()
        );
        $this->assertSame([], FakeNeuronProvider::$lastMessages);
    }

    public function test_a_pdf_with_text_never_reaches_the_model(): void
    {
        $this->fakeFile('contrato.pdf', self::pdfBytes('Contrato de servicio'));
        FakeNeuronProvider::$lastMessages = [];
        $this->fakeDescriber('should not be asked');

        $result = new ReadOneDriveDocumentAction($this->client(), '/contrato.pdf', agent: new Agent())->execute();

        $this->assertStringContainsString('Contrato de servicio', $result['text']);
        $this->assertArrayNotHasKey('note', $result);
        $this->assertSame([], FakeNeuronProvider::$lastMessages);
    }

    public function test_a_transcription_cut_at_the_output_limit_is_marked_not_passed_off_as_whole(): void
    {
        $this->fakeFile('scan.pdf', self::pdfBytes(''));
        $this->fakeDescriber(new class ("# Page 1\nFactura 0042") extends FakeNeuronProvider {
            public function chat(Message ...$messages): ProviderResponse
            {
                $response = parent::chat(...$messages);
                $response->message()->setStopReason('MAX_TOKENS');

                return $response;
            }
        });

        $result = new ReadOneDriveDocumentAction($this->client(), '/scan.pdf', agent: new Agent())->execute();

        $this->assertStringStartsWith("# Page 1\nFactura 0042", $result['text']);
        $this->assertStringEndsWith('[truncated: the model stopped before the end of the document]', $result['text']);
    }

    private function fakeDescriber(string|FakeNeuronProvider $answer): void
    {
        $provider = $answer instanceof FakeNeuronProvider ? $answer : new FakeNeuronProvider($answer);
        $this->app->instance(AttachmentDescriptionService::DESCRIPTION_PROVIDER_BINDING, $provider);
        $this->app->instance(AttachmentDescriptionService::AUDIO_PROVIDER_BINDING, $provider);
    }

    public function test_legacy_powerpoint_is_refused_before_download(): void
    {
        Http::fake(['*' => Http::response($this->meta('deck.ppt'), 200)]);

        $this->assertReason(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            fn () => new ReadOneDriveDocumentAction($this->client(), '/deck.ppt')->execute()
        );
        Http::assertSentCount(1);
    }

    public function test_edit_word_downloads_edits_and_replaces_with_etag(): void
    {
        Http::fake([
            '*/me/drive/items/I1/content' => fn (Request $request) => $request->method() === 'PUT'
                ? Http::response($this->meta('a.docx', '"e2"'), 200)
                : Http::response(WordDocument::create(['Hola mundo']), 200),
            '*' => Http::response($this->meta('a.docx'), 200),
        ]);

        $result = new EditWordDocumentAction(
            $this->client(),
            '/a.docx',
            ['mundo' => 'Kanvas'],
            []
        )->execute();

        $this->assertSame('"e2"', $result['item']['etag']);
        $this->assertSame(['mundo' => 1], $result['replaced']);
        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'PUT') {
                return false;
            }

            return $request->header('If-Match') === ['"e1"']
                && str_contains(WordDocument::readText($request->body()), 'Hola Kanvas');
        });
    }

    public function test_edit_excel_replaces_with_new_cells(): void
    {
        Http::fake([
            '*/me/drive/items/I1/content' => fn (Request $request) => $request->method() === 'PUT'
                ? Http::response($this->meta('a.xlsx', '"e2"'), 200)
                : Http::response(ExcelDocument::create([['Mes', 'Total']]), 200),
            '*' => Http::response($this->meta('a.xlsx'), 200),
        ]);

        new EditExcelDocumentAction(
            $this->client(),
            '/a.xlsx',
            sheet: null,
            cells: ['B1' => 'Suma'],
            appendRows: []
        )->execute();

        Http::assertSent(function (Request $request) {
            return $request->method() === 'PUT'
                && $request->header('If-Match') === ['"e1"']
                && ExcelDocument::read($request->body())['rows'][0][1] === 'Suma';
        });
    }

    public static function unsupportedFileNames(): array
    {
        return [
            'pdf' => ['informe.pdf'],
            'doc' => ['contrato.doc'],
            'xls' => ['ventas.xls'],
        ];
    }

    #[DataProvider('unsupportedFileNames')]
    public function test_editing_unsupported_files_does_not_download(string $name): void
    {
        Http::fake(['*' => Http::response($this->meta($name), 200)]);

        $this->assertReason(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            fn () => new EditWordDocumentAction(
                $this->client(),
                '/' . $name,
                ['a' => 'b'],
                []
            )->execute()
        );
        $this->assertReason(
            OneDriveErrorReasonEnum::UNSUPPORTED_TYPE,
            fn () => new EditExcelDocumentAction(
                $this->client(),
                '/' . $name,
                sheet: null,
                cells: ['A1' => 1],
                appendRows: []
            )->execute()
        );
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/content'));
    }

    public function test_each_edit_action_names_the_one_type_it_edits(): void
    {
        Http::fake(['*' => Http::response($this->meta('ventas.xlsx'), 200)]);

        try {
            new EditWordDocumentAction(
                $this->client(),
                '/ventas.xlsx',
                ['a' => 'b'],
                []
            )->execute();
            $this->fail('OneDriveException was not thrown');
        } catch (OneDriveException $e) {
            $this->assertSame('Only .docx files can be edited with this tool.', $e->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_edit_refuses_to_overwrite_without_a_version_tag(): void
    {
        Http::fake([
            '*/me/drive/items/I1/content' => Http::response(WordDocument::create(['Hola mundo']), 200),
            '*' => Http::response(['id' => 'I1', 'name' => 'a.docx', 'size' => 100], 200),
        ]);

        $this->assertReason(
            OneDriveErrorReasonEnum::REQUEST_FAILED,
            fn () => new EditWordDocumentAction(
                $this->client(),
                '/a.docx',
                ['mundo' => 'Kanvas'],
                []
            )->execute()
        );
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
    }

    public function test_edit_without_changes_makes_no_http_call(): void
    {
        Http::fake();

        $this->assertReason(
            OneDriveErrorReasonEnum::REQUEST_FAILED,
            fn () => new EditWordDocumentAction(
                $this->client(),
                '/a.docx',
                [],
                []
            )->execute()
        );
        $this->assertReason(
            OneDriveErrorReasonEnum::REQUEST_FAILED,
            fn () => new EditExcelDocumentAction(
                $this->client(),
                '/a.xlsx',
                sheet: null,
                cells: [],
                appendRows: []
            )->execute()
        );
        Http::assertNothingSent();
    }

    public function test_create_adds_the_missing_extension(): void
    {
        Http::fake(['*' => Http::response($this->meta('Ventas.xlsx'), 201)]);

        new CreateOneDriveDocumentAction(
            $this->client(),
            OneDriveDocumentTypeEnum::EXCEL,
            'Ventas',
            folder: null,
            content: [['Mes', 'Total']]
        )->execute();

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === 'https://graph.microsoft.com/v1.0/me/drive/root:/Ventas.xlsx:/content?@microsoft.graph.conflictBehavior=fail');
    }
}
