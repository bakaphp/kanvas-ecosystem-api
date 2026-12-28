<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\AgentRuntime\Harness\Actions\CollectSessionOutputFilesAction;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\SshClient;
use Kanvas\Users\Models\Users;
use Tests\Intelligence\Integration\Harness\Concerns\CreatesTaskSessions;
use Tests\Intelligence\Integration\Harness\Fakes\FakeCodingSshClient;
use Tests\TestCase;

/**
 * `.kanvas/out/` is what `.kanvas/send` writes into: the agent hands files back there and Kanvas
 * collects them on every poll. The collector removes each file (so the next poll does not re-send it),
 * and must never be talked into reaching a file outside that one folder.
 */
class CollectSessionOutputFilesTest extends TestCase
{
    use CreatesTaskSessions;
    use DatabaseTransactions;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    private const string WORKSPACE = '/srv/kanvas/agents/7/worktrees/01a1a8db';

    private const string CHECKOUT = '/Users/runner/Documents/Projects/App';

    /** @var list<string> */
    private array $storedBytes = [];

    private ?int $maxBytes = null;

    public function testABrowserJobCollectsFromKanvasOutUnderItsWorkspace(): void
    {
        $dir = self::WORKSPACE . '/.kanvas/out';
        $ssh = new FakeCodingSshClient([
            'find ' => $dir . "/brokers.csv\0" . $dir . "/report.md\0" . $dir . '/tour.mp4',
        ]);
        $ssh->files[$dir . '/brokers.csv'] = 'a,b,c';
        $ssh->files[$dir . '/report.md'] = '# done';
        $ssh->files[$dir . '/tour.mp4'] = 'video';

        $stored = $this->collect($ssh, $this->browserJob())->execute();

        $this->assertSame(
            ['brokers.csv', 'report.md', 'tour.mp4'],
            array_map(static fn (Filesystem $f): string => $f->name, $stored)
        );
        $find = $ssh->commandStartingWith('find ');
        $this->assertStringContainsString(escapeshellarg($dir), $find);
        $this->assertStringContainsString('-print0', $find);
        $this->assertStringContainsString("-name '*.mp4'", $find);
    }

    public function testAFactoryChatCollectsFromItsCheckoutDataPath(): void
    {
        $dir = self::CHECKOUT . '/.kanvas/out';
        $ssh = new FakeCodingSshClient(['find ' => $dir . '/comps.csv']);
        $ssh->files[$dir . '/comps.csv'] = 'x';

        $session = $this->createTaskSession(attributes: [
            'chat_session_id' => random_int(100000, 199999),
            'session_data_path' => self::CHECKOUT,
            'workspace_path' => null,
            'users_id' => auth()->user()->getId(),
        ]);

        $stored = $this->collect($ssh, $session)->execute();

        $this->assertSame(['comps.csv'], array_map(static fn (Filesystem $f): string => $f->name, $stored));
        $this->assertStringContainsString(escapeshellarg($dir), $ssh->commandStartingWith('find '));
    }

    public function testACollectedFileIsRemovedSoItIsNotSentAgain(): void
    {
        $dir = self::WORKSPACE . '/.kanvas/out';
        $ssh = new FakeCodingSshClient(['find ' => $dir . '/brokers.csv']);
        $ssh->files[$dir . '/brokers.csv'] = 'a,b';

        $this->collect($ssh, $this->browserJob())->execute();

        $this->assertContains('rm -f ' . escapeshellarg($dir . '/brokers.csv'), $ssh->commands);
    }

    /**
     * A unix filename cannot hold a `/`, but it can hold a newline. With a NUL-delimited listing the
     * whole thing is one record, and a record that is not a direct child of `.kanvas/out` is dropped —
     * so a crafted name never has another path downloaded or, worse, removed in its place.
     */
    public function testANameWithANewlineNeverReachesAnotherFile(): void
    {
        $dir = self::WORKSPACE . '/.kanvas/out';
        $secret = '/Users/runner/.ssh/id_ed25519';
        $ssh = new FakeCodingSshClient(['find ' => $dir . "/ok.csv\0" . $dir . "/evil.csv\n" . $secret]);
        $ssh->files[$dir . '/ok.csv'] = 'a';
        $ssh->files[$secret] = 'PRIVATE KEY';

        $stored = $this->collect($ssh, $this->browserJob())->execute();

        $this->assertSame(['ok.csv'], array_map(static fn (Filesystem $f): string => $f->name, $stored));
        $this->assertNotContains('PRIVATE KEY', $this->storedBytes);
        foreach ($ssh->commandsStartingWith('rm -f') as $rm) {
            $this->assertStringNotContainsString($secret, $rm);
        }
    }

    /**
     * `find -size` is read before the download; a file grown or swapped in between is caught on the bytes
     * actually received, not stored whole, and not removed (so nothing is silently lost either).
     */
    public function testAFileOverTheCapIsDroppedOnTheBytesReceived(): void
    {
        $dir = self::WORKSPACE . '/.kanvas/out';
        $ssh = new FakeCodingSshClient(['find ' => $dir . '/big.csv']);
        $ssh->files[$dir . '/big.csv'] = str_repeat('x', 64);
        $this->maxBytes = 16;

        $stored = $this->collect($ssh, $this->browserJob())->execute();

        $this->assertSame([], $stored);
        $this->assertNotContains('rm -f ' . escapeshellarg($dir . '/big.csv'), $ssh->commands);
    }

    private function browserJob(): AgentTaskSession
    {
        return $this->createTaskSession(attributes: [
            'workspace_path' => self::WORKSPACE,
            'attended_session_id' => random_int(100000, 199999),
            'users_id' => auth()->user()->getId(),
        ]);
    }

    private function collect(FakeCodingSshClient $ssh, AgentTaskSession $session): CollectSessionOutputFilesAction
    {
        $store = fn (string $localPath, string $name, Users $user): Filesystem => $this->fakeStore($localPath, $name, $user);
        $maxBytes = $this->maxBytes;

        return new class (
            $session,
            $ssh,
            $store,
            $maxBytes
        ) extends CollectSessionOutputFilesAction {
            public function __construct(
                AgentTaskSession $session,
                private readonly FakeCodingSshClient $ssh,
                private readonly Closure $store,
                private readonly ?int $maxBytesOverride
            ) {
                parent::__construct($session);
            }

            protected function openSshClient(): ?SshClient
            {
                return $this->ssh;
            }

            protected function maxBytes(): int
            {
                return $this->maxBytesOverride ?? parent::maxBytes();
            }

            protected function store(string $localPath, string $name, Users $user): Filesystem
            {
                return ($this->store)($localPath, $name, $user);
            }
        };
    }

    private function fakeStore(string $localPath, string $name, Users $user): Filesystem
    {
        $this->storedBytes[] = (string) file_get_contents($localPath);

        $filesystem = new Filesystem();
        $filesystem->apps_id = app(Apps::class)->getId();
        $filesystem->companies_id = $user->getCurrentCompany()->getId();
        $filesystem->users_id = $user->getId();
        $filesystem->name = $name;
        $filesystem->path = 'files/out/' . uniqid() . '-' . $name;
        $filesystem->url = 'https://cdn.example.test/' . $filesystem->path;
        $filesystem->file_type = pathinfo($name, PATHINFO_EXTENSION);
        $filesystem->size = (string) strlen(end($this->storedBytes));
        $filesystem->is_deleted = 0;
        $filesystem->saveOrFail();

        return $filesystem;
    }
}
