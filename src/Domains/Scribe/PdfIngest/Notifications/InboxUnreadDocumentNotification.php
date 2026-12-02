<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Notifications;

use Illuminate\Support\Facades\View;
use Kanvas\Companies\Models\Companies;
use Kanvas\Notifications\Notification;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Override;

/**
 * Mail-only, to the accounting approver: a document sent to the accounting inbox could not be read, so no
 * bill, expense or task came of it.
 */
class InboxUnreadDocumentNotification extends Notification
{
    private const string VIEW = 'emails.scribe.inbox-unread-document';

    public array $channels = ['mail'];

    public function __construct(Companies $company, PdfIngestLog $log)
    {
        parent::__construct($company, [
            'company' => $company,
        ]);

        $from = $log->from_email !== null ? " from {$log->from_email}" : '';

        $this->setSubject("A document{$from} could not be read");
        $this->setData([
            'company_name' => $company->name,
            'headline' => $this->getSubject(),
            'subject_line' => $log->subject,
            'file_name' => $log->filesystem?->name,
            'reason' => $log->rejected_reason,
            'inbox_log_id' => $log->getKey(),
        ]);
    }

    #[Override]
    public function getEmailContent(): string
    {
        return View::make(self::VIEW, $this->getData())->render();
    }
}
