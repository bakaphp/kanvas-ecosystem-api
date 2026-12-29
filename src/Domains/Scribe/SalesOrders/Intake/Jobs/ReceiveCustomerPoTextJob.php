<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Jobs;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Scribe\PdfIngest\Actions\RouteCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoIntakeNotifier;
use Kanvas\Users\Models\Users;

/**
 * A PO typed in the body of an email to the PO inbox, with nothing attached: there is no file for the ingest
 * log, so it goes straight to the intake and the mailbox's owner is told what became of it. A redelivered email
 * (same Message-Id) is taken once.
 */
final class ReceiveCustomerPoTextJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use KanvasJobsTrait;
    use Queueable;
    use SerializesModels;

    private const int DEDUPE_SECONDS = 604800;

    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly string $text,
        public readonly ?string $messageId,
        public readonly ?string $fromEmail,
        public readonly ?Users $actingUser,
        public readonly ?Users $notifyUser,
    ) {
        $this->onQueue('scribe-pdf-ingest');
    }

    public function handle(): void
    {
        $this->overwriteAppService($this->app);

        if ($this->messageId !== null && ! Cache::add($this->dedupeKey(), 1, self::DEDUPE_SECONDS)) {
            return;
        }

        $submitter = $this->actingUser ?? $this->notifyUser ?? $this->company->user;
        $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->app,
            seller: $this->company,
            submittedBy: $submitter,
            source: 'email',
            text: $this->text,
            senderEmail: RouteCustomerPoAction::emailAddress($this->fromEmail),
            sourceReference: $this->messageId,
            notify: $this->notifyUser,
        ))->execute();

        foreach ($result->all() as $each) {
            new CustomerPoIntakeNotifier()->intake(
                $each,
                $this->company,
                $this->notifyUser ?? $submitter,
                $this->fromEmail,
            );
        }
    }

    private function dedupeKey(): string
    {
        return "customer-po-text:{$this->app->getId()}:{$this->company->getId()}:" . sha1((string) $this->messageId);
    }
}
