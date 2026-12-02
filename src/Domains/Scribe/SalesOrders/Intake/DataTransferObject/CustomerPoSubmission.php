<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\DataTransferObject;

use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Users\Models\Users;

/**
 * One PO handed to the intake: a file, the text of an email, or what the inbox classifier already read from a
 * PDF, with whatever the person said about it. A plain value object, not Spatie Data: it never travels through
 * the queue. `fileBytes` is the file already read; without it the stored `file` is read through its storage.
 */
final readonly class CustomerPoSubmission
{
    /**
     * @param array<string, string>|null $columnMap a person's correction of the column map
     */
    public function __construct(
        public Apps $app,
        public Companies $seller,
        public Users $submittedBy,
        public string $source,
        public ?Filesystem $file = null,
        public ?string $fileBytes = null,
        public ?string $text = null,
        public ?Organization $client = null,
        public ?string $notes = null,
        public ?string $senderEmail = null,
        public ?string $sourceReference = null,
        public ?array $columnMap = null,
        /** @var array<string, mixed>|null the inbox classifier's extraction, when it already read the file */
        public ?array $extracted = null,
        /** who hears about the PO later (a refused quote); the PO mailbox's owner, or the person handing it in */
        public ?Users $notify = null,
        /** sha256 of the file when the caller already has it (the inbox log), so the file is not read twice */
        public ?string $contentHash = null,
    ) {
    }

    public function isFile(): bool
    {
        return $this->file !== null || $this->fileBytes !== null;
    }
}
