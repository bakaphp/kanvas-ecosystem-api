<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\NormalizesIdListParam;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Throwable;

/**
 * Files an email tool sends along, named by filesystem_id.
 *
 * The id comes from the model and any file of the tenant resolves, so this is for internal agents
 * only: a prospect who talks a customer-facing agent into an id would be mailed another prospect's
 * quote (Agents/CLAUDE.md, "no files on a customer surface"). A file that cannot go refuses the whole
 * send, because an email that says "attached" and carries nothing is what this exists to prevent.
 */
trait AttachesFilesToEmail
{
    use NormalizesIdListParam;

    private const int MAX_EMAIL_ATTACHMENTS = 10;

    // Mail servers refuse a message over about 25 MB, and its files travel a third larger than they are.
    private const int MAX_EMAIL_ATTACHMENT_MB = 18;

    protected function emailAttachmentsProperty(): ArrayProperty
    {
        return new ArrayProperty(
            name: 'attachment_filesystem_ids',
            description: 'Optional files to attach to the email, by filesystem_id — the ids in the "Attached file on '
                . 'this message" markers of the conversation, or ones an upload tool returned. Use it whenever the '
                . 'person asks you to send, forward or include a file. Up to ' . self::MAX_EMAIL_ATTACHMENTS
                . ' files, ' . self::MAX_EMAIL_ATTACHMENT_MB . ' MB together. The body never carries a file: do not '
                . 'write that one is attached unless its id is in this list.',
            required: false,
            items: new ToolProperty(
                name: 'filesystem_id',
                type: PropertyType::INTEGER,
                description: 'The id of a file already stored in Kanvas.',
            ),
            maxItems: self::MAX_EMAIL_ATTACHMENTS,
        );
    }

    /**
     * @param array<int, mixed>|int|string|null $filesystemIds as the model sent them
     *
     * @return Collection<int, Filesystem> in the order the ids were given
     *
     * @throws ValidationException with a message the model can act on; nothing may be sent when it does
     */
    protected function resolveEmailAttachments(
        array|int|string|null $filesystemIds,
        Apps $app,
        Companies $company
    ): Collection {
        $ids = $this->normalizeIds($filesystemIds);

        if ($ids === []) {
            return new Collection();
        }

        if (count($ids) > self::MAX_EMAIL_ATTACHMENTS) {
            throw new ValidationException(sprintf(
                'Nothing was sent: an email carries at most %d files and %d were asked for. Send fewer, or '
                . 'split them across emails.',
                self::MAX_EMAIL_ATTACHMENTS,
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

        if ($megabytes > self::MAX_EMAIL_ATTACHMENT_MB) {
            throw new ValidationException(sprintf(
                'Nothing was sent: these files are %.1f MB together and an email carries at most %d MB. '
                . 'Attach fewer, or tell the person the files are too large to email.',
                $megabytes,
                self::MAX_EMAIL_ATTACHMENT_MB,
            ));
        }

        return new Collection(array_map(fn (int $id): Filesystem => $files->get($id), $ids));
    }

    /**
     * The URL of a stored file ends in a generated name, so the name it was uploaded with travels
     * beside it.
     *
     * @param Collection<int, Filesystem> $files
     *
     * @return list<Attachment>
     */
    protected function emailAttachmentsByUrl(Collection $files): array
    {
        return $files
            ->map(fn (Filesystem $file): Attachment => new Attachment($file->url, $this->emailAttachmentName($file)))
            ->values()
            ->all();
    }

    protected function emailAttachmentName(Filesystem $file): string
    {
        return Str::trimToNull($file->name) ?? Str::fileNameFromUrl($file->url, 'attachment');
    }

    /**
     * @param Collection<int, Filesystem> $files
     *
     * @return list<array{filesystem_id: int, file_name: string}>
     */
    protected function describeEmailAttachments(Collection $files): array
    {
        return $files
            ->map(fn (Filesystem $file): array => [
                'filesystem_id' => (int) $file->getId(),
                'file_name' => $this->emailAttachmentName($file),
            ])
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, Filesystem> $files
     */
    protected function emailAttachmentsLine(Collection $files): string
    {
        if ($files->isEmpty()) {
            return '';
        }

        return "\n\nAttached: " . implode(', ', array_column($this->describeEmailAttachments($files), 'file_name'));
    }

    /**
     * Puts the files on the message that records the send, so the conversation shows what the email
     * carried. The email already left: a failure here is reported, never returned as a failed send.
     *
     * @param Collection<int, Filesystem> $files
     */
    protected function fileEmailAttachmentsOnMessage(Message $message, Collection $files): void
    {
        foreach ($files as $file) {
            try {
                $message->addFile($file, $this->emailAttachmentName($file));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
