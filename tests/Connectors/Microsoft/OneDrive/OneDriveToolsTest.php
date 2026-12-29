<?php

declare(strict_types=1);

namespace Tests\Connectors\Microsoft\OneDrive;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\ExcelDocument;
use Kanvas\Connectors\Microsoft\OneDrive\Documents\WordDocument;
use Kanvas\Connectors\Microsoft\OneDrive\OneDriveClient;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\CopyOneDriveItemTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\CreateOneDriveDocumentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\CreateOneDriveFolderTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\DeleteOneDriveItemTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\EditOneDriveExcelTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\EditOneDriveWordTableTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\EditOneDriveWordTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\FormatOneDriveWordTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\InspectOneDriveWordTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\ListOneDriveFolderTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\ListOneDriveVersionsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\MoveOneDriveItemTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\PlaceOneDriveWordImagesTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\ReadOneDriveDocumentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\RestoreOneDriveVersionTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\OneDrive\SearchOneDriveTool;
use NeuronAI\Tools\TrackByInputs;
use Override;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;
use ZipArchive;

class OneDriveToolsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_search_returns_items(): void
    {
        Http::fake([
            '*' => Http::response(['value' => [
                ['id' => 'I1', 'name' => 'contrato.docx', 'size' => 10, 'file' => ['mimeType' => 'x']],
            ]], 200),
        ]);

        $result = $this->tool(new SearchOneDriveTool())->__invoke(query: 'contrato');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['count']);
        $this->assertSame('contrato.docx', $result['items'][0]['name']);
    }

    public function test_search_limits_results_to_the_given_folder(): void
    {
        Http::fake([
            '*' => Http::response(['value' => [
                ['id' => 'I1', 'name' => 'contrato.docx', 'file' => [], 'parentReference' => ['path' => '/drive/root:/Legal']],
                ['id' => 'I2', 'name' => 'contrato-viejo.docx', 'file' => [], 'parentReference' => ['path' => '/drive/root:/Archivo']],
            ]], 200),
        ]);

        $result = $this->tool(new SearchOneDriveTool())->__invoke(query: 'contrato', folder: '/Legal');

        $this->assertTrue($result['success']);
        $this->assertSame(['contrato.docx'], array_column($result['items'], 'name'));
    }

    public function test_per_item_tools_budget_runs_per_inputs_and_delete_keeps_one_ceiling(): void
    {
        $perItem = [
            new ReadOneDriveDocumentTool(),
            new ListOneDriveFolderTool(),
            new EditOneDriveWordTool(),
            new EditOneDriveExcelTool(),
            new CreateOneDriveDocumentTool(),
            new CreateOneDriveFolderTool(),
        ];

        foreach ($perItem as $tool) {
            $this->assertContains(TrackByInputs::class, class_uses_recursive($tool), $tool::class);
        }

        $delete = new DeleteOneDriveItemTool();
        $this->assertNotContains(TrackByInputs::class, class_uses_recursive($delete));
        $this->assertSame('onedrive_delete_item', $delete->getRunKey());
    }

    public function test_a_confined_drive_tells_the_model_what_it_cannot_see(): void
    {
        [$app, $company] = $this->context();
        Http::fake(['*' => Http::response(['error' => ['message' => 'nope']], 404)]);

        $confined = new ListOneDriveFolderTool()
            ->withContext($app, $company, static::$cachedUser)
            ->withOneDriveClient(new OneDriveClient('token', rootFolder: '/Clientes'))
            ->__invoke(path_or_id: '/Documents');
        $whole = $this->tool(new ListOneDriveFolderTool())->__invoke(path_or_id: '/Documents');

        $this->assertSame('not_found', $confined['reason']);
        $this->assertStringContainsString('limited to one folder', $confined['scope']);
        $this->assertArrayNotHasKey('scope', $whole);
    }

    public function test_edit_word_rejects_invalid_json_without_calling_graph(): void
    {
        Http::fake();

        $result = $this->tool(new EditOneDriveWordTool())->__invoke(
            path_or_id: '/a.docx',
            replacements: '{bad',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_input', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_a_replacement_found_more_often_than_expected_saves_nothing(): void
    {
        $this->fakeFile('a.docx', WordDocument::create(['Gestor: Norte', 'Gestor: Sur']));

        $refused = $this->tool(new EditOneDriveWordTool())->__invoke(
            path_or_id: '/a.docx',
            replacements: '{"Gestor": "Empresa"}',
        );

        $this->assertSame('match_count_mismatch', $refused['reason']);
        $this->assertStringContainsString('Gestor: Sur', $refused['message']);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');

        $accepted = $this->tool(new EditOneDriveWordTool())->__invoke(
            path_or_id: '/a.docx',
            replacements: '{"Gestor": "Empresa"}',
            expected_matches: '{"Gestor": 2}',
        );

        $this->assertTrue($accepted['success'], $accepted['message'] ?? '');
        $this->assertSame(['Gestor' => 2], $accepted['replaced']);
    }

    public function test_edit_word_inserts_after_the_paragraph_named(): void
    {
        $this->fakeFile('a.docx', WordDocument::create(['Uno', 'Tres']));

        $result = $this->tool(new EditOneDriveWordTool())->__invoke(
            path_or_id: '/a.docx',
            insert_after: '[{"after": "Uno", "paragraphs": ["Dos"]}]',
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && WordDocument::readText($request->body()) === "Uno\nDos\nTres");
    }

    #[DataProvider('wordEdits')]
    public function test_each_word_tool_saves_what_it_was_asked(string $class, array $input, string $savedXml): void
    {
        $this->fakeFile('a.docx', self::wordDocumentWithTable(), photo: true);

        $result = $this->tool(new $class())->__invoke(...['path_or_id' => '/a.docx', ...$input]);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $saved = Http::recorded(fn (Request $request) => $request->method() === 'PUT')->first()[0]->body();
        $this->assertStringContainsString($savedXml, self::documentXml($saved));
    }

    public static function wordEdits(): array
    {
        return [
            'format' => [
                FormatOneDriveWordTool::class,
                ['changes' => '[{"text": "Hola", "alignment": "justify", "italic": true}]'],
                '<w:jc w:val="both"/>',
            ],
            'table' => [
                EditOneDriveWordTableTool::class,
                ['table' => 1, 'cells' => '[{"row": 1, "column": 1, "text": "Nuevo"}]', 'add_rows' => '[["Fila", 2]]'],
                'Nuevo',
            ],
            'images' => [
                PlaceOneDriveWordImagesTool::class,
                ['images' => '[{"image": "/foto.jpg", "after": "Hola", "caption": "Foto 1", "width_cm": 5}]'],
                'descr="Foto 1"',
            ],
        ];
    }

    public function test_inspect_reports_the_structure_a_text_and_a_table(): void
    {
        $this->fakeFile('a.docx', self::wordDocumentWithTable());
        $inspect = fn (mixed ...$input) => $this->tool(new InspectOneDriveWordTool())->__invoke('/a.docx', ...$input);

        $this->assertSame(1, $inspect()['total_tables']);
        $this->assertSame(1, $inspect(text: 'Hola')['matches'][0]['occurrence']);
        $this->assertSame(['Uno', 'Dos'], $inspect(table: 1)['rows'][0]['cells']);
    }

    public function test_a_long_document_is_continued_through_the_tool(): void
    {
        $this->fakeFile('n.txt', str_repeat('a', 40000) . 'final');

        $result = $this->tool(new ReadOneDriveDocumentTool())->__invoke(path_or_id: '/n.txt', offset: 40000);

        $this->assertSame('final', $result['text']);
    }

    public function test_versions_and_moves_through_the_tools(): void
    {
        Http::fake([
            '*/versions' => Http::response(['value' => [['id' => '1.0']]]),
            '*/restoreVersion' => Http::response('', 204),
            '*' => Http::response(['id' => 'I1', 'name' => 'a.docx']),
        ]);

        $listed = $this->tool(new ListOneDriveVersionsTool())->__invoke(path_or_id: '/a.docx');
        $restored = $this->tool(new RestoreOneDriveVersionTool())->__invoke(path_or_id: '/a.docx', version_id: '1.0');
        $moved = $this->tool(new MoveOneDriveItemTool())->__invoke(path_or_id: '/a.docx', name: 'b');

        $this->assertSame('1.0', $listed['versions'][0]['id']);
        $this->assertSame('1.0', $restored['restored']);
        $this->assertTrue($moved['success']);
    }

    public function test_a_copy_still_running_is_reported_as_in_progress(): void
    {
        Http::fake([
            '*/copy' => Http::response('', 202),
            '*' => Http::response(['id' => 'I1', 'name' => 'a.docx', 'parentReference' => ['id' => 'F']]),
        ]);

        $result = $this->tool(new CopyOneDriveItemTool())->__invoke(path_or_id: '/a.docx', name: 'b');

        $this->assertTrue($result['success']);
        $this->assertSame('in_progress', $result['status']);
    }

    #[DataProvider('badWordInputs')]
    public function test_word_tools_refuse_bad_input_without_calling_graph(string $class, array $input): void
    {
        Http::fake();

        $result = $this->tool(new $class())->__invoke(...['path_or_id' => '/a.docx', ...$input]);

        $this->assertSame('invalid_input', $result['reason']);
        Http::assertNothingSent();
    }

    public static function badWordInputs(): array
    {
        return [
            'expected for a text not replaced' => [EditOneDriveWordTool::class, [
                'replacements' => '{"a": "b"}',
                'expected_matches' => '{"c": 2}',
            ]],
            'insertion without paragraphs' => [EditOneDriveWordTool::class, ['insert_after' => '[{"after": "x"}]']],
            'unknown key' => [FormatOneDriveWordTool::class, ['changes' => '[{"text": "x", "color": "red"}]']],
            'unknown alignment' => [FormatOneDriveWordTool::class, ['changes' => '[{"text": "x", "alignment": "top"}]']],
            'nothing to format' => [FormatOneDriveWordTool::class, ['changes' => '[{"text": "x"}]']],
            'row zero' => [EditOneDriveWordTableTool::class, [
                'table' => 1,
                'cells' => '[{"row": 0, "column": 1, "text": "x"}]',
            ]],
            'image with no place' => [PlaceOneDriveWordImagesTool::class, ['images' => '[{"image": "/a.jpg"}]']],
            'caption on a replaced image' => [PlaceOneDriveWordImagesTool::class, [
                'images' => '[{"image": "/a.jpg", "replace": 1, "caption": "x"}]',
            ]],
            'copy to the same place' => [CopyOneDriveItemTool::class, []],
            'a path as a name' => [MoveOneDriveItemTool::class, ['name' => '../x']],
        ];
    }

    public function test_edit_excel_rejects_wrong_json_shape_without_calling_graph(): void
    {
        Http::fake();

        $result = $this->tool(new EditOneDriveExcelTool())->__invoke(
            path_or_id: '/a.xlsx',
            append_rows: '["not", "rows"]',
        );

        $this->assertSame('invalid_input', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_edit_excel_applies_cells(): void
    {
        $this->fakeFile('a.xlsx', ExcelDocument::create([['Mes', 'Total']]));

        $result = $this->tool(new EditOneDriveExcelTool())->__invoke(
            path_or_id: '/a.xlsx',
            cells: '{"B1": "Suma"}',
        );

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && ExcelDocument::read($request->body())['rows'][0][1] === 'Suma');
    }

    public function test_create_document_rejects_unknown_type(): void
    {
        Http::fake();

        $result = $this->tool(new CreateOneDriveDocumentTool())->__invoke(type: 'pdf', name: 'x');

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_input', $result['reason']);
        Http::assertNothingSent();
    }

    public function test_delete_moves_to_recycle_bin(): void
    {
        Http::fake(fn (Request $request) => $request->method() === 'DELETE'
            ? Http::response('', 204)
            : Http::response(['id' => 'I1', 'name' => 'a.docx', 'file' => []], 200));

        $result = $this->tool(new DeleteOneDriveItemTool())->__invoke(path_or_id: 'I1');

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/me/drive/items/I1'));
    }

    public function test_delete_refuses_the_drive_root_without_calling_graph(): void
    {
        Http::fake();

        foreach (['', '/', '//', '  ', "\r", "/\r/"] as $target) {
            $result = $this->tool(new DeleteOneDriveItemTool())->__invoke(path_or_id: $target);

            $this->assertFalse($result['success']);
            $this->assertSame('invalid_input', $result['reason']);
        }

        Http::assertNothingSent();
    }

    public function test_an_invalid_argument_from_below_is_a_request_failure_not_invalid_input(): void
    {
        $client = new class ('token') extends OneDriveClient {
            #[Override]
            public function delete(string $pathOrId): void
            {
                throw new InvalidArgumentException('broken internals');
            }
        };
        [$app, $company] = $this->context();

        $result = new DeleteOneDriveItemTool()
            ->withContext($app, $company, static::$cachedUser)
            ->withOneDriveClient($client)
            ->__invoke(path_or_id: 'I1');

        $this->assertFalse($result['success']);
        $this->assertSame('request_failed', $result['reason']);
    }

    public function test_a_missing_upload_url_is_reported_as_request_failed(): void
    {
        $content = $this->wordDocumentOver4Mb();
        Http::fake([
            '*/createUploadSession' => Http::response([], 200),
            '*/me/drive/items/I1/content' => Http::response($content, 200),
            '*' => Http::response(['id' => 'I1', 'name' => 'a.docx', 'size' => strlen($content), 'eTag' => '"e1"'], 200),
        ]);

        $result = $this->tool(new EditOneDriveWordTool())->__invoke(
            path_or_id: '/a.docx',
            replacements: '{"Hola": "Adios"}',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('request_failed', $result['reason']);
        $this->assertSame('OneDrive did not return an upload URL', $result['message']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/me/drive/items/I1/createUploadSession'));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
    }

    public function test_file_changed_is_returned_to_the_agent(): void
    {
        Http::fake([
            '*/me/drive/items/I1/content' => fn (Request $request) => $request->method() === 'PUT'
                ? Http::response(['error' => ['message' => 'changed']], 412)
                : Http::response(WordDocument::create(['Hola mundo']), 200),
            '*' => Http::response(['id' => 'I1', 'name' => 'a.docx', 'size' => 100, 'eTag' => '"e1"'], 200),
        ]);

        $result = $this->tool(new EditOneDriveWordTool())->__invoke(
            path_or_id: '/a.docx',
            replacements: '{"Hola": "Adios"}',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('file_changed', $result['reason']);
    }

    public function test_every_tool_has_a_literal_description_and_agent_tool_attribute(): void
    {
        $classes = [
            SearchOneDriveTool::class,
            ListOneDriveFolderTool::class,
            ReadOneDriveDocumentTool::class,
            EditOneDriveWordTool::class,
            EditOneDriveExcelTool::class,
            CreateOneDriveDocumentTool::class,
            CreateOneDriveFolderTool::class,
            DeleteOneDriveItemTool::class,
            CopyOneDriveItemTool::class,
            EditOneDriveWordTableTool::class,
            FormatOneDriveWordTool::class,
            InspectOneDriveWordTool::class,
            ListOneDriveVersionsTool::class,
            MoveOneDriveItemTool::class,
            PlaceOneDriveWordImagesTool::class,
            RestoreOneDriveVersionTool::class,
        ];

        foreach ($classes as $class) {
            $this->assertNotNull(AgentTool::fromClass($class), $class);
            $description = new ReflectionProperty($class, 'description')->getDefaultValue();
            $this->assertIsString($description, $class);
            $this->assertNotSame('', $description, $class);
        }
    }

    private static function wordDocumentWithTable(): string
    {
        $word = new PhpWord();
        $section = $word->addSection();
        $section->addText('Hola');
        $row = $section->addTable()->addRow();
        $row->addCell(2000)->addText('Uno');
        $row->addCell(2000)->addText('Dos');
        $path = tempnam(sys_get_temp_dir(), 'kanvas-docx-test');

        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private static function documentXml(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kanvas-docx-test');

        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive();
            $zip->open($path);

            return (string) $zip->getFromName('word/document.xml');
        } finally {
            @unlink($path);
        }
    }

    private static function jpeg(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(40, 20));

        return (string) ob_get_clean();
    }

    private function fakeFile(string $name, string $content, bool $photo = false): void
    {
        Http::fake([
            ...($photo ? [
                '*/me/drive/root:/foto.jpg:' => Http::response(['id' => 'P1', 'name' => 'foto.jpg', 'size' => 10]),
                '*/me/drive/items/P1/content' => Http::response(self::jpeg()),
            ] : []),
            '*/me/drive/items/I1/content' => fn (Request $request) => $request->method() === 'PUT'
                ? Http::response(['id' => 'I1', 'name' => $name, 'size' => 1, 'eTag' => '"e2"'], 200)
                : Http::response($content, 200),
            '*' => Http::response(['id' => 'I1', 'name' => $name, 'size' => 100, 'eTag' => '"e1"'], 200),
        ]);
    }

    /**
     * Random bytes do not compress, so the stored media entry keeps the archive above the simple-upload limit.
     */
    private function wordDocumentOver4Mb(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kanvas-docx-test');

        try {
            file_put_contents($path, WordDocument::create(['Hola mundo']));
            $zip = new ZipArchive();
            $zip->open($path);
            $zip->addFromString('word/media/padding.bin', random_bytes(OneDriveClient::SIMPLE_UPLOAD_MAX_BYTES + 1024));
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    private function tool(object $tool): object
    {
        [$app, $company] = $this->context();

        return $tool
            ->withContext($app, $company, static::$cachedUser)
            ->withOneDriveClient(new OneDriveClient('token'));
    }

    private function context(): array
    {
        return [app(Apps::class), static::$cachedUser->getCurrentCompany()];
    }
}
