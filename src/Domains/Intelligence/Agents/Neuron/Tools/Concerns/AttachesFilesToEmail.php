<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\DataTransferObject\Attachment;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Social\Messages\Models\Message;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Throwable;

/**
 * Files an email tool sends along, named by filesystem_id. Internal agents only, for the reason
 * ResolvesFilesToSend gives.
 */
trait AttachesFilesToEmail
{
    use ResolvesFilesToSend;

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
        return $this->resolveFilesToSend(
            $filesystemIds,
            $app,
            $company,
            self::MAX_EMAIL_ATTACHMENTS,
            self::MAX_EMAIL_ATTACHMENT_MB,
            'an email',
        );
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
            ->map(fn (Filesystem $file): Attachment => new Attachment($file->url, $this->sentFileName($file)))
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

        return "\n\nAttached: " . implode(', ', array_column($this->describeSentFiles($files), 'file_name'));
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
                $message->addFile($file, $this->sentFileName($file));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
