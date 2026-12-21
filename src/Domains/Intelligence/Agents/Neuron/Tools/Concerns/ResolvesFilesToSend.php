<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Services\FilesystemServices;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\NormalizesIdListParam;

/**
 * Files a send tool carries, named by filesystem_id.
 *
 * The id comes from the model and any file of the tenant resolves, so this is for internal agents
 * only: a prospect who talks a customer-facing agent into an id would be sent another prospect's
 * quote (Agents/CLAUDE.md, "no files on a customer surface"). A file that cannot go refuses the whole
 * send, because a message that says "attached" and carries nothing is what this exists to prevent.
 */
trait ResolvesFilesToSend
{
    use NormalizesIdListParam;

    /**
     * @param array<int, mixed>|int|string|null $filesystemIds as the model sent them
     * @param string $carrier what carries the files, as a refusal names it: "an email", "a Slack message"
     *
     * @return Collection<int, Filesystem> in the order the ids were given
     *
     * @throws ValidationException with a message the model can act on; nothing may be sent when it does
     */
    protected function resolveFilesToSend(
        array|int|string|null $filesystemIds,
        Apps $app,
        Companies $company,
        int $maxFiles,
        int $maxMegabytes,
        string $carrier,
    ): Collection {
        $ids = $this->normalizeIds($filesystemIds);

        if ($ids === []) {
            return new Collection();
        }

        if (count($ids) > $maxFiles) {
            throw new ValidationException(sprintf(
                'Nothing was sent: %s carries at most %d files and %d were asked for. Send fewer, or '
                . 'split them across several sends.',
                $carrier,
                $maxFiles,
                count($ids),
            ));
        }

        $files = Filesystem::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(fn (Filesystem $file): int => (int) $file->getId());

        $unavailable = array_values(array_filter(
            $ids,
            fn (int $id): bool => Str::trimToNull($files->get($id)?->url) === null
        ));

        if ($unavailable !== []) {
            throw new ValidationException(
                'Nothing was sent: this company has no file to attach with filesystem_id '
                . implode(', ', $unavailable) . '. Use the ids from the attachment markers or an upload tool, '
                . 'never a guessed one, and tell the person if the file cannot be found.'
            );
        }

        $megabytes = $files->sum(fn (Filesystem $file): int => (int) $file->size) / (1024 * 1024);

        if ($megabytes > $maxMegabytes) {
            throw new ValidationException(sprintf(
                'Nothing was sent: these files are %.1f MB together and %s carries at most %d MB. '
                . 'Attach fewer, or tell the person the files are too large to send this way.',
                $megabytes,
                $carrier,
                $maxMegabytes,
            ));
        }

        return new Collection(array_map(fn (int $id): Filesystem => $files->get($id), $ids));
    }

    /**
     * The URL of a stored file ends in a generated name, so the name it was uploaded with is used.
     */
    protected function sentFileName(Filesystem $file): string
    {
        return Str::trimToNull($file->name) ?? Str::fileNameFromUrl($file->url, 'attachment');
    }

    /**
     * @param Collection<int, Filesystem> $files
     *
     * @return list<array{filesystem_id: int, file_name: string}>
     */
    protected function describeSentFiles(Collection $files): array
    {
        return $files
            ->map(fn (Filesystem $file): array => [
                'filesystem_id' => (int) $file->getId(),
                'file_name' => $this->sentFileName($file),
            ])
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, Filesystem> $files
     *
     * @return list<array{filename: string, contents: string}>
     */
    protected function readFilesToSend(Collection $files): array
    {
        return $files
            ->map(fn (Filesystem $file): array => [
                'filename' => $this->sentFileName($file),
                'contents' => FilesystemServices::readBytes($file),
            ])
            ->values()
            ->all();
    }
}
