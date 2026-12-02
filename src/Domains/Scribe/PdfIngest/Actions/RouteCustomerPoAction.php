<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Actions;

use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\PdfIngest\DataTransferObject\PdfIngestInput;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * A customer PO from the PO inbox becomes its sales order (ReceiveCustomerPoAction), and the log says how it
 * went: the sales order it made, the one already registered under that PO number, or why a person has to look.
 * A PDF arrives already read by the classifier; a spreadsheet is read by the intake's column map.
 */
class RouteCustomerPoAction
{
    public const string LINKED_ENTITY_TYPE = 'sales_order';

    /**
     * @param array<string, mixed>|null $extracted the classifier's reading; null for a spreadsheet
     */
    public function __construct(
        private readonly PdfIngestLog $log,
        private readonly PdfIngestInput $input,
        private readonly ?array $extracted,
        private readonly ?UserInterface $user,
    ) {
    }

    public function execute(): void
    {
        try {
            $result = new ReceiveCustomerPoAction(new CustomerPoSubmission(
                app: $this->input->app,
                seller: $this->input->company,
                submittedBy: $this->submitter(),
                source: 'email',
                file: $this->input->pdf,
                senderEmail: self::emailAddress($this->input->fromEmail),
                sourceReference: $this->input->messageId,
                extracted: $this->extracted,
                notify: $this->input->notifyUser,
                contentHash: $this->log->content_sha256,
            ))->execute();
        } catch (Throwable $e) {
            report($e);
            // A ValidationException is written for a person. Anything else (a database error and its SQL, a
            // provider's message) stays in the report: this reason is mailed to the owner and shown on the screen.
            $this->log->status = PdfIngestStatusEnum::FAILED;
            $this->log->rejected_reason = $e instanceof ValidationException
                ? "The PO could not be turned into a sales order: {$e->getMessage()}"
                : 'The PO could not be turned into a sales order because of an error on our side. '
                    . 'It has been reported. Send it again to try again.';

            return;
        }

        $this->log->linked_entity_type = $result->salesOrder !== null ? self::LINKED_ENTITY_TYPE : null;
        $this->log->linked_entity_id = $result->salesOrder?->getId();
        $this->log->status = match ($result->outcome) {
            CustomerPoIntakeResult::CREATED => PdfIngestStatusEnum::ENTITY_CREATED,
            CustomerPoIntakeResult::DUPLICATE => PdfIngestStatusEnum::IGNORED_DUPLICATE,
            default => PdfIngestStatusEnum::NEEDS_REVIEW,
        };
        $this->log->rejected_reason = $result->problems === [] ? null : implode(' ', $result->problems);
    }

    /**
     * "Julie Lynn <julie@artsupplydepo.test>" or a bare address, as Mailgun hands the sender.
     */
    public static function emailAddress(?string $from): ?string
    {
        $from = Str::trimToNull($from);

        if ($from !== null && preg_match('/<([^>]+)>/', $from, $match) === 1) {
            return Str::trimToNull($match[1]);
        }

        return $from;
    }

    private function submitter(): Users
    {
        $user = $this->user instanceof Users ? $this->user : ($this->input->notifyUser ?? $this->input->company->user);

        return $user ?? throw new ValidationException('The company has no owner to file the PO as.');
    }
}
