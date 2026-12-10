<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Actions;

use Baka\Support\Str;
use Baka\Support\TempFile;
use Illuminate\Http\UploadedFile;
use Kanvas\Connectors\OpenCode\SshClient as CodingSshClient;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\SshClient;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * Brings the agent's screenshots out of a finished workspace, into Kanvas Filesystem.
 *
 * `.kanvas/shots/` is excluded from the diff on purpose and the worktree is reaped after a day, so
 * without this the only person who ever saw a screenshot was whoever pulled it over SSH by hand.
 * Read from `workspace_path`, a host path on both runtimes, never from `session_data_path`.
 *
 * Never fails a run: an SSH or upload error is reported and the announcement goes out without pictures.
 */
class CollectSessionScreenshotsAction
{
    public const string DIRECTORY = '.kanvas/shots';

    public const int MAX_FILES = 10;

    public const int MAX_BYTES = 10_485_760;

    public function __construct(
        protected readonly AgentTaskSession $session,
    ) {
    }

    /**
     * @return list<Filesystem>
     */
    public function execute(): array
    {
        $workspace = $this->root();
        $user = $this->session->user ?? $this->session->agent?->user;

        if ($workspace === null || $user === null) {
            return [];
        }

        $client = null;

        try {
            // Inside the try on purpose: `fromMachine()` logs in eagerly, and a session is often being
            // finalized precisely because its machine stopped answering.
            $client = $this->openSshClient();

            return $client === null ? [] : $this->collect($client, $workspace, $user);
        } catch (Throwable $e) {
            report($e);

            return [];
        } finally {
            $client?->disconnect();
        }
    }

    /**
     * @return list<Filesystem>
     */
    private function collect(SshClient $client, string $workspace, Users $user): array
    {
        $stored = [];

        foreach ($this->listFiles($client, $workspace) as $remote) {
            $local = TempFile::path(pathinfo($remote, PATHINFO_EXTENSION) ?: 'bin');

            // Per file: one upload that fails must not discard the ones already stored.
            try {
                if (! $client->downloadToFile($remote, $local)) {
                    continue;
                }

                // Re-check the size on the bytes we actually received: `find -size` is read before the
                // download, so a file grown or swapped in between would otherwise land whole.
                if (filesize($local) > $this->maxBytes()) {
                    continue;
                }

                $stored[] = $this->store($local, basename($remote), $user);
                $this->collected($client, $remote);
            } catch (Throwable $e) {
                report($e);
            } finally {
                TempFile::delete($local);
            }
        }

        return $stored;
    }

    /**
     * The session directory whose collector-folder is read. Screenshots come from the Kanvas workspace;
     * an output collector that also serves factory chats overrides this (their checkout is the data path).
     */
    protected function root(): ?string
    {
        return Str::trimToNull((string) $this->session->workspace_path);
    }

    /**
     * After a file is stored. Screenshots stay in place; an output collector removes the file so the
     * next poll does not send it again.
     */
    protected function collected(SshClient $client, string $remote): void
    {
    }

    /**
     * `find -size` rounds up to whole kilobytes, so `-size -<cap+1>k` keeps files up to the cap. The
     * result is NUL-delimited and every path is validated in PHP: a unix filename cannot hold a `/`, but
     * it can hold a newline, and a newline-delimited listing would then yield a stray extra entry the
     * `rm` in `collected()` could delete. Keep only a real direct child of the collector folder.
     *
     * @return list<string>
     */
    private function listFiles(SshClient $client, string $workspace): array
    {
        $directory = rtrim($workspace . '/' . $this->directory(), '/');

        $names = implode(' -o ', array_map(
            static fn (string $extension): string => "-name '*." . $extension . "'",
            array_keys($this->mimeTypes())
        ));

        $output = $client->exec(
            'find ' . escapeshellarg($directory)
            . ' -maxdepth 1 -type f \\( ' . $names . ' \\)'
            . ' -size -' . (int) ($this->maxBytes() / 1024 + 1) . 'k -print0 2>/dev/null',
            60
        );

        $allowed = $this->mimeTypes();
        $files = [];

        foreach (explode("\0", $output) as $path) {
            if ($path === '' || dirname($path) !== $directory) {
                continue;
            }

            $name = basename($path);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if ($name === '' || str_contains($name, "\n") || ! isset($allowed[$extension])) {
                continue;
            }

            $files[$path] = true;
        }

        ksort($files);

        return array_slice(array_keys($files), 0, $this->maxFiles());
    }

    /**
     * The collector's spec, one method each so another kind of file (`.kanvas/out/`) is a
     * subclass, not a second copy of the transfer.
     */
    protected function directory(): string
    {
        return self::DIRECTORY;
    }

    /**
     * @return array<string, string> extension => mime type
     */
    protected function mimeTypes(): array
    {
        return ['png' => 'image/png'];
    }

    protected function maxFiles(): int
    {
        return self::MAX_FILES;
    }

    protected function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    protected function openSshClient(): ?SshClient
    {
        $machine = $this->session->machine;

        return $machine === null ? null : CodingSshClient::fromMachine($machine);
    }

    protected function store(string $localPath, string $name, Users $user): Filesystem
    {
        return new FilesystemServices($this->session->app, $this->session->company)->upload(
            new UploadedFile(
                path: $localPath,
                originalName: $name,
                mimeType: $this->mimeTypes()[strtolower(pathinfo($name, PATHINFO_EXTENSION))]
                    ?? 'application/octet-stream',
                test: true
            ),
            $user
        );
    }
}
