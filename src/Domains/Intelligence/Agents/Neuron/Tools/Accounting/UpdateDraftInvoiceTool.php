<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Str;
use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\TakesInvoiceLines;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesInvoiceForTool;
use Kanvas\Intelligence\Tools\Traits\AnnouncesAgentEdits;
use Kanvas\Intelligence\Tools\Traits\ReportsToolOutcome;
use Kanvas\Scribe\ElectronicInvoicing\Services\EcfIssuanceService;
use Kanvas\Scribe\Invoices\Actions\EditDraftInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\Enums\DraftInvoiceApprovalEnum;
use Kanvas\Scribe\Invoices\Enums\DraftInvoiceEditRefusalEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Exceptions\DraftInvoiceEditException;
use Kanvas\Scribe\Invoices\Models\Invoice;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;

#[AgentTool(name: 'Update Draft Invoice', category: 'accounting')]
class UpdateDraftInvoiceTool extends Tool
{
    use AnnouncesAgentEdits;
    use HasKanvasContext;
    use ReportsToolOutcome;
    use ResolvesInvoiceForTool;
    use TakesInvoiceLines;
    use TrackByInputs;

    private const string NOT_CHANGED_AND_WHY = 'Say the invoice was NOT changed and why.';

    protected string $name = 'update_draft_invoice';

    protected ?string $description = 'Replaces the lines of a DRAFT invoice, and its memo when given. This is how a draft '
        . 'is corrected: never discard it to create another. The lines you give are the whole invoice afterwards, so '
        . 'include the ones that stay. A draft made by a billing schedule (a payment of a quote\'s SOW) keeps its total: '
        . 'reword, merge or split its lines, but they must add up to the same amount. A pending approval is withdrawn '
        . 'and asked again, so the approver sees the new lines; the reply gives approval_request_id, or '
        . 'approve_by_target when the request is reached by target_type and target_id instead. An issued or sent '
        . 'invoice is not edited here: correct it '
        . 'with draft_credit_note / draft_debit_note or void_ar_invoice. A draft that already carries a fiscal number '
        . 'or was already approved cannot be changed.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'invoice_id',
                type: PropertyType::INTEGER,
                description: 'The Kanvas invoice id of the draft (from find_invoice, create_ar_invoice or a quote\'s invoices).',
                required: true,
            ),
            $this->invoiceLinesProperty(
                'Every line the invoice has after the edit. On a company that issues e-CF every line must give '
                . 'tax_rate (18 for ITBIS, 0 when exempt).',
                required: true,
            ),
            new ToolProperty(
                name: 'memo',
                type: PropertyType::STRING,
                description: 'New memo for the invoice. Leave empty to keep the one it has.',
                required: false,
            ),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    public function __invoke(int $invoice_id, array $lines, ?string $memo = null): array
    {
        $invoice = $this->resolveInvoice($invoice_id);
        if (is_array($invoice)) {
            return $this->notFound($invoice, guidance: 'Nothing was changed. Confirm the id with find_invoice.');
        }

        // Asked before the lines are read, so an issued invoice is refused for what it is, not for its lines.
        $refusal = EditDraftInvoiceAction::whyNotEditable($invoice);
        if ($refusal !== null) {
            return $this->denied($refusal, guidance: self::NOT_CHANGED_AND_WHY);
        }

        if ($lines === []) {
            return $this->invalidArgs('Give at least one line. Nothing was changed.');
        }

        $memo = Str::trimToNull($memo);
        $lineData = $this->invoiceLinesFrom(
            $lines,
            $memo ?? $invoice->notes,
            new EcfIssuanceService()->issuesEcf($invoice),
            'Nothing was changed.'
        );

        if (is_string($lineData)) {
            return $this->invalidArgs($lineData);
        }

        $edit = new EditDraftInvoiceAction(
            invoice: $invoice,
            data: InvoiceData::forUpdate($invoice, $lineData, $memo),
            user: $this->contextUser(),
            origin: ApprovalOriginEnum::AGENT,
            withdrawApprovals: fn (Invoice $draft): int => $this->withdrawApprovals($draft),
        );

        try {
            $invoice = $edit->execute();
        } catch (DraftInvoiceEditException $e) {
            return match ($e->refusal) {
                DraftInvoiceEditRefusalEnum::NOT_EDITABLE => $this->denied(
                    $e->getMessage(),
                    guidance: self::NOT_CHANGED_AND_WHY
                ),
                DraftInvoiceEditRefusalEnum::SCHEDULED_TOTAL => $this->denied(
                    $e->getMessage(),
                    guidance: 'Nothing was changed. Give lines that add up to the same total, tax included.'
                ),
                DraftInvoiceEditRefusalEnum::APPROVAL_NOT_WITHDRAWN => $this->denied(
                    $e->getMessage(),
                    $this->approvalState($invoice),
                    'Say the invoice was NOT changed and that its approval is as it was.'
                ),
                DraftInvoiceEditRefusalEnum::UPDATE_FAILED => $this->denied(
                    $e->getMessage(),
                    ['approval' => $this->approvalOutcome($edit), ...$this->approvalState($invoice)],
                    'Say the invoice was NOT changed.'
                ),
            };
        }

        $this->announceAgentEdit($invoice);

        return $this->ok(
            [
                'invoice_id' => $invoice->getId(),
                'quote_id' => $invoice->quote_id,
                'document_status' => $invoice->document_status->value,
                'currency' => $invoice->currency,
                'total' => (float) $invoice->total_native,
                'lines' => $invoice->lines()->count(),
                'approval' => $this->approvalOutcome($edit),
                ...$this->approvalState($invoice),
            ],
            $invoice->document_status === InvoiceDocumentStatusEnum::DRAFT
                ? 'The draft now has the lines you gave. It is still a draft: nothing was issued or sent.'
                : 'The invoice has the lines you gave, and submitting it again issued it: it is no longer a draft.'
        );
    }

    /**
     * @return int how many requests were waiting
     */
    protected function withdrawApprovals(Invoice $invoice): int
    {
        return EditDraftInvoiceAction::withdrawApprovals($invoice);
    }

    /**
     * Read back, never assumed: the request found before the edit is closed, and quoting it would point
     * the person at a dead one.
     *
     * A tenant with no approval policy waits on the legacy queue, whose row ids the approval tools do
     * not take: there the request is reached by its target, so no id is given.
     *
     * @return array{approval_pending: bool, approval_request_id: ?int, approve_by_target: ?array{target_type: string, target_id: int}}
     */
    private function approvalState(Invoice $invoice): array
    {
        $request = $invoice->pendingApproval();
        $onLegacyQueue = $request === null && $invoice->pendingLegacyApprovals()->exists();

        return [
            'approval_pending' => $request !== null || $onLegacyQueue,
            'approval_request_id' => $request?->getId(),
            'approve_by_target' => $onLegacyQueue
                ? [
                    'target_type' => 'invoice',
                    'target_id' => $invoice->getId(),
                ]
                : null,
        ];
    }

    /**
     * What became of the approval, in the words the model reports from.
     */
    private function approvalOutcome(EditDraftInvoiceAction $edit): string
    {
        return $edit->approval === DraftInvoiceApprovalEnum::NOT_REQUESTED
            ? 'not_requested: ' . $edit->approvalFailure
                . ' Tell the person the draft is waiting on nobody and has to be submitted again.'
            : $edit->approval->value;
    }
}
