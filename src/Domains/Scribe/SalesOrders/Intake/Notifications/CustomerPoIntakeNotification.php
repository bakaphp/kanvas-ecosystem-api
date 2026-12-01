<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Notifications;

use Illuminate\Support\Facades\View;
use Kanvas\Companies\Models\Companies;
use Kanvas\Notifications\Notification;
use Override;

/**
 * Mail-only: what the PO intake did with a customer's PO, to the person who owns the PO mailbox. A PO became a
 * sales order to review, could not be read and needs a person, or was confirmed but the ERP refused the quote.
 */
class CustomerPoIntakeNotification extends Notification
{
    public const string RECEIVED = 'received';
    public const string NEEDS_REVIEW = 'needs_review';
    public const string QUOTE_FAILED = 'quote_failed';

    private const string VIEW = 'emails.scribe.customer-po-intake';

    public array $channels = ['mail'];

    /**
     * @param list<string> $details what the person should look at, one sentence each
     */
    public function __construct(
        Companies $seller,
        string $kind,
        string $headline,
        array $details = [],
        ?string $link = null,
    ) {
        parent::__construct($seller, [
            'company' => $seller,
        ]);

        $this->setSubject($headline);
        $this->setData([
            'company_name' => $seller->name,
            'kind' => $kind,
            'headline' => $headline,
            'details' => $details,
            'link' => $link,
        ]);
    }

    #[Override]
    public function getEmailContent(): string
    {
        return View::make(self::VIEW, $this->getData())->render();
    }
}
