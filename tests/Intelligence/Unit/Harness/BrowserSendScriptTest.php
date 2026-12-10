<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Illuminate\Support\Facades\File;
use Kanvas\Connectors\OpenCode\Services\SessionContextBuilder;
use Override;
use Tests\TestCase;

/**
 * Runs the real `.kanvas/send` under `sh`: the browser job may call it on any path, so what it refuses
 * is the boundary between the job's files and everything else on the Mac.
 */
class BrowserSendScriptTest extends TestCase
{
    private string $root;
    private string $workspace;
    private string $downloads;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/kanvas-send-' . bin2hex(random_bytes(6));
        $this->workspace = $this->root . '/agents/7/worktrees/session';
        $this->downloads = $this->root . '/.kanvas-browser/downloads';

        File::ensureDirectoryExists($this->workspace . '/.kanvas');
        File::ensureDirectoryExists($this->downloads);
        File::put($this->workspace . '/.kanvas/send', SessionContextBuilder::sendScript($this->downloads));
        chmod($this->workspace . '/.kanvas/send', 0755);
    }

    #[Override]
    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function testAFileInTheJobsFolderIsQueued(): void
    {
        File::put($this->workspace . '/comps.csv', 'a,b');

        [$code, $output] = $this->send('comps.csv');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('queued for the chat: comps.csv', $output);
        $this->assertSame('a,b', File::get($this->workspace . '/.kanvas/out/comps.csv'));
    }

    public function testAFileOutsideTheJobsFolderIsRefused(): void
    {
        File::put($this->root . '/secret.json', '{}');

        foreach ([$this->root . '/secret.json', '../../../../secret.json'] as $path) {
            [$code, $output] = $this->send($path);

            $this->assertSame(1, $code, $path);
            $this->assertStringContainsString('refused', $output, $path);
        }

        $this->assertFileDoesNotExist($this->workspace . '/.kanvas/out/secret.json');
    }

    public function testASymlinkOutOfTheJobsFolderIsRefused(): void
    {
        File::put($this->root . '/secret.json', '{}');
        symlink($this->root . '/secret.json', $this->workspace . '/innocent.json');

        [$code] = $this->send('innocent.json');

        $this->assertSame(1, $code);
        $this->assertFileDoesNotExist($this->workspace . '/.kanvas/out/innocent.json');
    }

    public function testADownloadIsSentByNameWithSpacesKept(): void
    {
        File::put($this->downloads . '/listings (1).xlsx', 'xlsx');

        $list = $this->send('--downloads')[1];
        [$code, $output] = $this->send('--download', 'listings (1).xlsx');

        $this->assertStringContainsString('listings (1).xlsx', $list);
        $this->assertSame(0, $code, $output);
        $this->assertSame('xlsx', File::get($this->workspace . '/.kanvas/out/listings (1).xlsx'));
    }

    public function testADownloadNameCannotBeAPath(): void
    {
        File::put($this->root . '/secret.json', '{}');

        foreach (['../../secret.json', '/etc/hosts', '..'] as $name) {
            [$code, $output] = $this->send('--download', $name);

            $this->assertSame(1, $code, $name);
            $this->assertStringContainsString('refused', $output, $name);
        }
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function send(string ...$arguments): array
    {
        $command = 'cd ' . escapeshellarg($this->workspace) . ' && .kanvas/send '
            . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';

        exec($command, $lines, $code);

        return [$code, implode("\n", $lines)];
    }
}
