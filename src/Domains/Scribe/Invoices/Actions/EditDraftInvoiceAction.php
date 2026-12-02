<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Invoices\Actions;

use Baka\Support\Money;
use Baka\Users\Contracts\UserInterface;
use Closure;
use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Approvals\Services\ApprovalOriginService;
use Kanvas\Scribe\ElectronicInvoicing\Support\EcfCompliance;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\Enums\DraftInvoiceApprovalEnum;
use Kanvas\Scribe\Invoices\Enums\DraftInvoiceEditRefusalEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Exceptions\DraftInvoiceEditException;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Throwable;

/**
 * The one way a draft invoice's content is changed by a person or an agent: a screen, the agent's
 * update_draft_invoice and a line-by-line edit all come through here, so none of them can skip a rule.
 *
 * UpdateInvoiceAction only knows "a draft may be rewritten". This adds what makes rewriting it safe:
 *   - a draft that holds a fiscal number, or was already approved, keeps its content;
 *   - a draft made by a billing schedule keeps its total: the schedule sized its other payments against it;
 *   - an approval the draft is waiting on is withdrawn before the edit and asked again after it, so nobody
 *     approves lines they never saw.
 *
 * `approval` and `approvalFailure` say what became of that approval, also when the edit itself failed.
 */
class EditDraftInvoiceAction
{
    /** A billing schedule sized its other payments against this one, so an edit may not move it by a cent. */
    private const string TOTAL_TOLERANCE = '0.005';

    public DraftInvoiceApprovalEnum $approval = DraftInvoiceApprovalEnum::NONE_PENDING;
    public ?string $approvalFailure = null;

    /**
     * @param (Closure(Invoice): int)|null $withdrawApprovals how many requests were waiting; the real
     *                                                      withdrawal when left out
     */
    public function __construct(
        protected readonly Invoice $invoice,
        protected readonly InvoiceData $data,
        protected readonly ?UserInterface $user,
        protected readonly ApprovalOriginEnum $origin,
        protected readonly ?Closure $withdrawApprovals = null,
    ) {
    }

    /**
     * Null when the draft's content may change.
     */
    public static function whyNotEditable(Invoice $invoice): ?string
    {
        if ($invoice->document_status !== InvoiceDocumentStatusEnum::DRAFT) {
            return "Invoice {$invoice->getId()} is {$invoice->document_status->value}, not a draft: correct it with a "
                . 'credit or debit note, or void it.';
        }

        if (EcfCompliance::hasNumber($invoice)) {
            return "Invoice {$invoice->getId()} already holds fiscal number " . EcfCompliance::number($invoice)
                . ', so its content is fixed.';
        }

        // An approved draft is on its way to being issued (or failed there and will be retried): new
        // lines would go out under an approval that never saw them.
        if ($invoice->isApproved()) {
            return "Invoice {$invoice->getId()} was already approved, so its lines cannot change under that approval.";
        }

        return null;
    }

    /**
     * @throws DraftInvoiceEditException when its content may not change
     */
    public static function assertEditable(Invoice $invoice): void
    {
        $refusal = self::whyNotEditable($invoice);

        if ($refusal !== null) {
            throw new DraftInvoiceEditException(DraftInvoiceEditRefusalEnum::NOT_EDITABLE, $refusal);
        }
    }

    /**
     * @return int how many requests were waiting
     */
    public static function withdrawApprovals(Invoice $invoice): int
    {
        return new WithdrawInvoiceApprovalsAction($invoice, 'draft edited')->execute();
    }

    public function execute(): Invoice
    {
        $invoice = $this->invoice;
        self::assertEditable($invoice);
        $this->assertKeepsScheduledTotal();

        // Withdrawn before the edit, never after: an edit that outlives a failed withdrawal leaves the old
        // request approvable, and approving it issues lines its approver never saw.
        try {
            $wasAwaitingApproval = $this->withdraw() > 0;
        } catch (Throwable $e) {
            report($e);

            throw new DraftInvoiceEditException(
                DraftInvoiceEditRefusalEnum::APPROVAL_NOT_WITHDRAWN,
                "The approval waiting on invoice {$invoice->getId()} could not be withdrawn, so nothing was changed: "
                . $e->getMessage()
            );
        }

        // Someone may have approved it while it was being withdrawn.
        self::assertEditable($invoice->refresh());

        try {
            $invoice = new UpdateInvoiceAction(
                invoice: $invoice,
                data: $this->data,
                user: $this->user,
            )->execute();
        } catch (Throwable $e) {
            report($e);

            // The rows are as they were, so the draft goes back to its approver rather than waiting on
            // nobody. The model is not: the action filled it before the rollback, and a request built
            // from it would describe an invoice that does not exist.
            $invoice->refresh();
            $this->askAgainWhen($wasAwaitingApproval);

            throw new DraftInvoiceEditException(
                DraftInvoiceEditRefusalEnum::UPDATE_FAILED,
                "Updating invoice {$invoice->getId()} failed: {$e->getMessage()}"
            );
        }

        $this->askAgainWhen($wasAwaitingApproval);

        // A policy that no longer asks anyone issues the invoice on submission, so the status is read after it.
        return $invoice->refresh();
    }

    private function assertKeepsScheduledTotal(): void
    {
        $invoice = $this->invoice;

        if ($invoice->billingScheduleId() === null) {
            return;
        }

        $total = Money::of($this->data->totals()[0]['total']);
        $scheduled = Money::of($invoice->total_native);

        if ($total->minus($scheduled)->abs()->isGreaterThan(self::TOTAL_TOLERANCE)) {
            throw new DraftInvoiceEditException(
                DraftInvoiceEditRefusalEnum::SCHEDULED_TOTAL,
                "Invoice {$invoice->getId()} is a payment of a billing schedule and keeps its total of "
                . Money::format($scheduled, $invoice->currency) . '; the lines given add up to '
                . Money::format($total, $invoice->currency) . '. The schedule\'s other payments are sized against '
                . 'this one.'
            );
        }
    }

    private function withdraw(): int
    {
        return ($this->withdrawApprovals ?? self::withdrawApprovals(...))($this->invoice);
    }

    /**
     * A new request for the draft as it now stands. A failure leaves a draft nobody was asked about, which is
     * true by then (its old request is withdrawn) and which `approval` says.
     */
    private function askAgainWhen(bool $wasAwaitingApproval): void
    {
        if (! $wasAwaitingApproval) {
            return;
        }

        try {
            ApprovalOriginService::during(
                $this->origin,
                fn (): Invoice => new SubmitInvoiceForApprovalAction($this->invoice, $this->user)->execute(),
            );
            $this->approval = DraftInvoiceApprovalEnum::REQUESTED_AGAIN;
        } catch (Throwable $e) {
            report($e);
            $this->approval = DraftInvoiceApprovalEnum::NOT_REQUESTED;
            $this->approvalFailure = $e->getMessage();
        }
    }
}
