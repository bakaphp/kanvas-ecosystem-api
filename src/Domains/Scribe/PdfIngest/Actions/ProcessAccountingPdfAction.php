<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Actions;

use Baka\Users\Contracts\UserInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Kanvas\Companies\Models\Companies;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Scribe\Banking\Actions\IngestBankStatementFromInboxAction;
use Kanvas\Scribe\Ledger\Enums\AccountTypeEnum;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\PdfIngest\Contracts\PdfClassifierServiceInterface;
use Kanvas\Scribe\PdfIngest\Contracts\PdfContentHasherInterface;
use Kanvas\Scribe\PdfIngest\DataTransferObject\PdfClassificationResult;
use Kanvas\Scribe\PdfIngest\DataTransferObject\PdfIngestInput;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestDocumentTypeEnum;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestInboxEnum;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Exceptions\UnsupportedDocumentTypeException;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\PdfIngest\Notifications\InboxUnreadDocumentNotification;
use Kanvas\Scribe\PdfIngest\Services\InboxAgentHandOffService;
use Kanvas\Scribe\PdfIngest\Services\RemotePdfContentHasherService;
use Kanvas\Scribe\PdfIngest\Traits\ResolvesPdfClassifierTrait;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoIntakeNotifier;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use Kanvas\Scribe\Setup\Services\AccountingSetupStateService;
use Throwable;

/**
 * The orchestrator. One inbound PDF → one PdfIngestLog row → optionally one Scribe entity.
 *
 * Idempotent on (apps_id, message_id, filesystem_id) — re-running the same stored attachment returns
 * the existing log row instead of double-processing. Mailgun sometimes redelivers, so this matters.
 *
 * Routing matrix:
 *
 *   expense_receipt      → ProposeExpenseFromPdfAction → draft Expense + attached receipt
 *                          status=entity_created
 *   vendor_invoice       → ProposeBillFromPdfAction → bill submitted for approval, status=entity_created;
 *                          vendor/GL unresolved → DRAFT bill, status=needs_review; known vendor invoice
 *                          number → status=ignored_duplicate
 *   vendor_quote         → log only, status=quote_inbound_logged
 *   our_invoice/our_quote → log only, status=ignored_our_doc
 *   remittance_advice / customer_po / credit_request → RouteReceivablesDocumentAction, status=routed_to_ar
 *                          (the AR agent gets the task; a remittance is matched to open invoices, never applied)
 *   (customer PO inbox)  customer_po, or any spreadsheet → RouteCustomerPoAction → sales order,
 *                          status=entity_created or needs_review; anything else → rejected; the mailbox
 *                          owner is told, no agent task
 *   unknown              → log only, status=rejected_unknown + rejected_reason
 *   (classifier throws)  → status=failed + rejected_reason, reported unless the file type is unreadable;
 *                          the PO inbox keeps it waiting as a customer_po, the accounting inbox mails
 *                          its approver (unread())
 *
 * All routing decisions happen inside one accounting-DB transaction so the log row is always written
 * with the entity link consistent. Every processed PDF then gets one `scribe.document.ingested` ledger
 * event carrying its outcome (OUTCOMES), and what needs an agent becomes its task (InboxAgentHandOffService).
 */
class ProcessAccountingPdfAction
{
    use ResolvesPdfClassifierTrait;

    public const string INGESTED_EVENT = 'scribe.document.ingested';

    private const array CLASSIFIED_FILE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];

    /** Every `outcome` an ingested event can carry (outcomeOf()). */
    public const array OUTCOMES = [
        'bill_created',
        'expense_created',
        'bank_statement_created',
        'needs_review',
        'routed_to_ar',
        'duplicate',
        'rejected',
        'failed',
    ];

    public function __construct(
        public readonly PdfIngestInput $input,
        public readonly ?UserInterface $user = null,
        protected readonly ?PdfClassifierServiceInterface $classifier = null,
        protected readonly ?PdfContentHasherInterface $hasher = null,
        protected readonly bool $isRetry = false,
    ) {
    }

    public function execute(): PdfIngestLog
    {
        // Only a retry of the same queued job takes over a pending row: the run that left it is gone, while
        // a second delivery may find the first one still reading.
        $interrupted = $this->isRetry ? $this->pendingRow() : null;
        $existing = $interrupted === null ? $this->findExistingByMessageId() : null;

        if ($existing !== null) {
            return $existing;
        }

        return $this->announce($this->process($interrupted));
    }

    /**
     * The queue gave up on the document, and a row left pending shows as being read for good.
     */
    public function giveUp(Throwable $e): void
    {
        $log = $this->pendingRow();

        if ($log !== null) {
            $this->announce($this->unread($log, $e));
        }
    }

    private function announce(PdfIngestLog $log): PdfIngestLog
    {
        $this->recordOutcome($log);

        if ($this->input->customerPoInbox) {
            new CustomerPoIntakeNotifier()->fromLog(
                $log,
                $this->input->notifyUser ?? $this->input->company->user
            );
        } else {
            new InboxAgentHandOffService()->handOff($log);
        }

        return $log;
    }

    private function process(?PdfIngestLog $interrupted): PdfIngestLog
    {
        // Path 2 — content hash dedup. Compute once, check against prior ingests; if we've already
        // processed this exact PDF (regardless of how it arrived), short-circuit and link the new
        // log row to the pre-existing entity.
        $contentHash = $this->resolveHasher()->hash($this->input->pdf);
        $priorWithSameHash = $this->input->customerPoInbox
            && ReceiveCustomerPoAction::lacksOrders($this->input->company, $contentHash)
                ? null
                : $this->findPriorWithSameHash($contentHash);

        $log = $interrupted ?? $this->createPendingLog();
        $log->content_sha256 = $contentHash;

        if ($priorWithSameHash !== null) {
            $log->status = PdfIngestStatusEnum::IGNORED_DUPLICATE;
            $log->document_type = $priorWithSameHash->document_type;
            $log->confidence = (float) $priorWithSameHash->confidence;
            $log->extracted_payload = $priorWithSameHash->extracted_payload;
            $log->linked_entity_type = $priorWithSameHash->linked_entity_type;
            $log->linked_entity_id = $priorWithSameHash->linked_entity_id;
            $log->rejected_reason = $this->duplicateReason($priorWithSameHash);
            $log->processed_at = Carbon::now();

            if ($this->input->customerPoInbox) {
                $this->keepOtherOrders($log, $contentHash);
            }

            $log->save();

            return $log->refresh();
        }

        try {
            $result = $this->spreadsheetPo() ?? $this->resolveClassifier()->classify(
                pdf: $this->input->pdf,
                hints: [
                    'from_email' => $this->input->fromEmail,
                    'from_name' => $this->input->fromName,
                    'subject' => $this->input->subject,
                    'company_name' => $this->input->company->name ?? null,
                ],
            );
        } catch (Throwable $e) {
            return $this->unread($log, $e);
        }

        return DB::connection('accounting')->transaction(function () use ($log, $result): PdfIngestLog {
            $log->document_type = $result->document_type;
            $log->confidence = $result->confidence;
            $log->extracted_payload = $result->extracted;
            $log->classification_reasoning = $result->reasoning;

            $this->routeByDocumentType($log, $result->extracted ?? []);

            $log->processed_at = Carbon::now();
            $log->save();

            return $log->refresh();
        });
    }

    /**
     * The document was never read, so nothing can be made from it. A file type nobody can read is the
     * sender's mistake and only goes on the row; anything else (the file could not be fetched, every provider
     * failed or timed out) is ours and is reported. On the PO inbox the row waits as a customer PO, so it is
     * on the list a person works from; the accounting inbox has no such list, so its approver is told.
     */
    private function unread(PdfIngestLog $log, Throwable $e): PdfIngestLog
    {
        $retryable = ! $e instanceof UnsupportedDocumentTypeException;

        if ($retryable) {
            Log::error('Scribe.PdfIngest classifier failed', [
                'pdf_ingest_log_id' => $log->id,
                'exception' => $e->getMessage(),
            ]);
            report($e);
        }

        // The exception's own words (a provider's message, a file URL) are for the report, never for the
        // person: this reason is mailed to them and shown on the screen.
        $log->status = PdfIngestStatusEnum::FAILED;
        $log->rejected_reason = $retryable
            ? 'The document could not be read because of an error on our side, so nothing was created from it. '
                . 'It has been reported. Send it again to try again.'
            : $e->getMessage();
        $log->processed_at = Carbon::now();

        if ($retryable && $this->input->customerPoInbox) {
            $log->document_type = PdfIngestDocumentTypeEnum::CUSTOMER_PO;
        }

        $log->save();

        if (! $this->input->customerPoInbox) {
            $this->tellApprover($log);
        }

        return $log->refresh();
    }

    /**
     * Best-effort: the failure is already on the log row, so a mail that fails is reported, never thrown
     * back at the inbound email.
     */
    private function tellApprover(PdfIngestLog $log): void
    {
        try {
            $company = Companies::getById((int) $log->companies_id);

            Notification::send(
                [new AccountingSetupStateService()->approverOrOwner($company)],
                new InboxUnreadDocumentNotification($company, $log)
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Scoped by filesystem_id, not message_id alone: one email with N attachments shares ONE
     * Message-Id, so message_id alone would collapse every attachment after the first into the
     * first's log. Whole-email redelivery gets new Filesystem rows and is caught by Path 2.
     */
    private function findExistingByMessageId(): ?PdfIngestLog
    {
        if ($this->input->messageId === null || $this->input->messageId === '') {
            return null;
        }

        return $this->rowsOfThisDelivery()->first();
    }

    private function pendingRow(): ?PdfIngestLog
    {
        return $this->rowsOfThisDelivery()
            ->where('status', PdfIngestStatusEnum::PENDING->value)
            ->first();
    }

    /**
     * @return Builder<PdfIngestLog>
     */
    private function rowsOfThisDelivery(): Builder
    {
        return PdfIngestLog::query()
            ->where('apps_id', $this->input->app->getId())
            ->where('companies_id', $this->input->company->getId())
            ->where('message_id', $this->input->messageId)
            ->where('filesystem_id', (int) $this->input->pdf->getKey());
    }

    /**
     * The further orders of a file of several POs, so the owner hears of each one again.
     */
    private function keepOtherOrders(PdfIngestLog $log, string $hash): void
    {
        $others = ReceiveCustomerPoAction::standingWithHash($this->input->company, $hash)
            ->reject(static fn (SalesOrder $order): bool => $order->getId() === (int) $log->linked_entity_id)
            ->map(static fn (SalesOrder $order): array => [
                'sales_order_id' => $order->getId(),
                'outcome' => CustomerPoIntakeResult::DUPLICATE,
            ])
            ->values()
            ->all();

        if ($others !== []) {
            $log->inbound_metadata = [
                ...(array) $log->inbound_metadata,
                RouteCustomerPoAction::OTHER_ORDERS => $others,
            ];
        }
    }

    /**
     * Path 2 — find a prior log row for this tenant with the same content hash that produced a
     * usable outcome (created an entity or logged as informational). FAILED + REJECTED_UNKNOWN
     * rows are NOT considered duplicates — re-processing them might succeed.
     *
     * On the PO inbox a prior ingest only counts when it made a sales order that still stands: a PO left for
     * review (unknown client, unreadable) or dismissed made nothing, and one whose order was cancelled is free
     * to come in again. Sending it again has to be read again.
     */
    private function findPriorWithSameHash(string $contentHash): ?PdfIngestLog
    {
        return PdfIngestLog::query()
            ->where('apps_id', $this->input->app->getId())
            ->where('companies_id', $this->input->company->getId())
            ->where('content_sha256', $contentHash)
            ->whereNotIn('status', [
                PdfIngestStatusEnum::FAILED->value,
                PdfIngestStatusEnum::REJECTED_UNKNOWN->value,
                PdfIngestStatusEnum::PENDING->value,
                PdfIngestStatusEnum::DISMISSED->value,
            ])
            ->when(
                $this->input->customerPoInbox,
                fn (Builder $query) => $query
                    ->where('linked_entity_type', RouteCustomerPoAction::LINKED_ENTITY_TYPE)
                    ->whereIn(
                        'linked_entity_id',
                        SalesOrder::query()
                            ->fromApp($this->input->app)
                            ->fromCompany($this->input->company)
                            ->standing()
                            ->select('id')
                    )
            )
            ->orderBy('id')
            ->first();
    }

    /**
     * A person reads this on the screen and in the owner's mail, so it names the order, not the log row.
     */
    private function duplicateReason(PdfIngestLog $prior): string
    {
        $salesOrder = $prior->linkedSalesOrder();

        return $salesOrder !== null
            ? "Already received: this file is sales order {$salesOrder->order_number}."
            : "Duplicate of pdf_ingest_log #{$prior->id} (same content hash). "
                . 'Linked to the existing entity rather than re-creating.';
    }

    private function createPendingLog(): PdfIngestLog
    {
        $log = new PdfIngestLog();
        $log->apps_id = $this->input->app->getId();
        $log->companies_id = $this->input->company->getId();
        $log->filesystem_id = (int) $this->input->pdf->getKey();
        $log->inbox = PdfIngestInboxEnum::forCustomerPoInbox($this->input->customerPoInbox);
        $log->message_id = $this->input->messageId;
        $log->from_email = $this->input->fromEmail;
        $log->from_name = $this->input->fromName;
        $log->subject = $this->input->subject;
        $log->inbound_metadata = $this->input->inboundMetadata;
        $log->document_type = PdfIngestDocumentTypeEnum::UNKNOWN;
        $log->confidence = 0.0;
        $log->status = PdfIngestStatusEnum::PENDING;
        $log->users_id = $this->user?->getId();
        $log->save();

        return $log;
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function routeByDocumentType(PdfIngestLog $log, array $extracted): void
    {
        if ($this->input->customerPoInbox) {
            $this->routeCustomerPoInbox($log, $extracted);

            return;
        }

        switch ($log->document_type) {
            case PdfIngestDocumentTypeEnum::EXPENSE_RECEIPT:
                $this->routeExpenseReceipt($log, $extracted);

                return;
            case PdfIngestDocumentTypeEnum::VENDOR_INVOICE:
                $this->routeVendorInvoice($log, $extracted, (float) $log->confidence);

                return;
            case PdfIngestDocumentTypeEnum::VENDOR_QUOTE:
                $log->status = PdfIngestStatusEnum::QUOTE_INBOUND_LOGGED;
                $log->rejected_reason = 'Inbound vendor quote — no GL entity created (informational only).';

                return;
            case PdfIngestDocumentTypeEnum::BANK_STATEMENT:
                new IngestBankStatementFromInboxAction($log, $this->input, $this->user)->execute();

                return;
            case PdfIngestDocumentTypeEnum::REMITTANCE_ADVICE:
            case PdfIngestDocumentTypeEnum::CUSTOMER_PO:
            case PdfIngestDocumentTypeEnum::CREDIT_REQUEST:
                new RouteReceivablesDocumentAction($log, $this->input, $extracted)->execute();

                return;
            case PdfIngestDocumentTypeEnum::OUR_INVOICE:
            case PdfIngestDocumentTypeEnum::OUR_QUOTE:
                $log->status = PdfIngestStatusEnum::IGNORED_OUR_DOC;
                $log->rejected_reason = 'This is one of our outgoing documents — already in DB. Forwarded copy ignored.';

                return;
            case PdfIngestDocumentTypeEnum::UNKNOWN:
            default:
                $log->status = PdfIngestStatusEnum::REJECTED_UNKNOWN;
                $log->rejected_reason = $log->rejected_reason
                    ?? 'Document could not be classified as an accounting document.';

                return;
        }
    }

    /**
     * The PO inbox acts on customer POs only: anything else sent there (an invoice, a statement) is logged and
     * refused, never turned into a bill.
     *
     * @param  array<string, mixed>  $extracted
     */
    private function routeCustomerPoInbox(PdfIngestLog $log, array $extracted): void
    {
        if ($log->document_type !== PdfIngestDocumentTypeEnum::CUSTOMER_PO) {
            $log->status = PdfIngestStatusEnum::REJECTED_UNKNOWN;
            $log->rejected_reason = "This is not a customer PO ({$log->document_type->value}): "
                . 'the PO inbox only takes purchase orders.';

            return;
        }

        new RouteCustomerPoAction(
            $log,
            $this->input,
            $extracted === [] ? null : $extracted,
            $this->user
        )->execute();
    }

    /**
     * A spreadsheet or a CSV in the PO inbox is read as a PO by the intake's column map: the classifier reads
     * PDFs and pictures only.
     */
    private function spreadsheetPo(): ?PdfClassificationResult
    {
        $type = strtolower((string) $this->input->pdf->file_type);

        if (! $this->input->customerPoInbox || in_array($type, self::CLASSIFIED_FILE_TYPES, true)) {
            return null;
        }

        return new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 1.0,
            reasoning: "A {$type} file sent to the customer PO inbox is read as a PO.",
        );
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function routeVendorInvoice(PdfIngestLog $log, array $extracted, float $confidence): void
    {
        $bill = new ProposeBillFromPdfAction(
            app: $this->input->app,
            company: $this->input->company,
            pdf: $this->input->pdf,
            extracted: $extracted,
            pdfIngestLogId: (int) $log->id,
            user: $this->user,
            fromEmail: $this->input->fromEmail,
            confidence: $confidence,
        )->execute();

        if ($bill === null) {
            $log->status = PdfIngestStatusEnum::FAILED;
            $log->rejected_reason = $this->explainProposeFailure('Bill', $extracted);

            return;
        }

        $log->linked_entity_type = 'bill';
        $log->linked_entity_id = (int) $bill->id;

        // Path 3 hands back the bill that already carries this vendor invoice number.
        if ((int) $bill->pdf_ingest_log_id !== (int) $log->id) {
            $log->status = PdfIngestStatusEnum::IGNORED_DUPLICATE;
            $log->rejected_reason = "Duplicate of bill #{$bill->id} (same vendor invoice number {$bill->bill_number}).";

            return;
        }

        $reviewReason = $bill->inboxReviewReason();
        $log->status = $reviewReason !== null ? PdfIngestStatusEnum::NEEDS_REVIEW : PdfIngestStatusEnum::ENTITY_CREATED;
        $log->rejected_reason = $reviewReason;
    }

    /**
     * @param  array<string, mixed>  $extracted
     */
    private function routeExpenseReceipt(PdfIngestLog $log, array $extracted): void
    {
        $expense = new ProposeExpenseFromPdfAction(
            app: $this->input->app,
            company: $this->input->company,
            pdf: $this->input->pdf,
            extracted: $extracted,
            user: $this->user,
            fromEmail: $this->input->fromEmail,
        )->execute();

        if ($expense === null) {
            $log->status = PdfIngestStatusEnum::FAILED;
            $log->rejected_reason = $this->explainProposeFailure('Expense', $extracted);

            return;
        }

        $log->status = PdfIngestStatusEnum::ENTITY_CREATED;
        $log->linked_entity_type = 'expense';
        $log->linked_entity_id = (int) $expense->id;
    }

    /**
     * Translate a Propose action's `return null` into a useful operator-facing reason.
     *
     * The two failure modes — "extraction garbage" vs "tenant COA not seeded" — need very
     * different operator follow-ups, but the Propose actions return null in both cases. Inspect
     * the extracted payload + the live COA to figure out which one fired, so the rejected_reason
     * row in `pdf_ingest_log` actually tells the operator what to do.
     *
     * @param  array<string, mixed>  $extracted
     */
    private function explainProposeFailure(string $kind, array $extracted): string
    {
        $total = $extracted['total'] ?? null;
        if (! is_numeric($total) || (float) $total <= 0) {
            return "{$kind} creation skipped — LLM extraction had no usable `total` (got: "
                . var_export($total, true) . '). Re-classify the PDF or improve the prompt.';
        }

        $hasExpenseAccount = Account::query()
            ->where('apps_id', $this->input->app->getId())
            ->where('companies_id', $this->input->company->getId())
            ->where('is_deleted', false)
            ->where('account_type', AccountTypeEnum::EXPENSE->value)
            ->exists();

        if (! $hasExpenseAccount) {
            return "{$kind} creation skipped — no expense accounts exist in this tenant's COA. "
                . 'Seed the chart of accounts first: '
                . '`ChartOfAccountsSeederService::seedUsDefault($appId, $companyId)`.';
        }

        return "{$kind} creation skipped — no specific cause identified. "
            . 'Check the orchestrator logs for details.';
    }

    /**
     * One event per PDF, anchored to the same Filesystem row as `scribe.document.email_received`, so the
     * document's timeline (and the AP agent reading the ledger) sees what arrived and what became of it.
     * Best-effort: the ingest is already recorded on the log row.
     */
    private function recordOutcome(PdfIngestLog $log): void
    {
        try {
            new AppendEventAction(
                new EventData(
                    app: $this->input->app,
                    company: $this->input->company,
                    sourceDomain: 'Scribe',
                    eventType: self::INGESTED_EVENT,
                    status: $log->status === PdfIngestStatusEnum::FAILED ? EventStatusEnum::ERROR : EventStatusEnum::INFO,
                    sourceEntityType: Filesystem::class,
                    sourceEntityId: (int) $this->input->pdf->getKey(),
                    actorType: $this->user !== null ? 'User' : 'System',
                    actorId: $this->user?->getId(),
                    payload: [
                        'outcome' => $this->outcomeOf($log),
                        'pdf_ingest_log_id' => $log->id,
                        'document_type' => $log->document_type->value,
                        'status' => $log->status->value,
                        'linked_entity_type' => $log->linked_entity_type,
                        'linked_entity_id' => $log->linked_entity_id,
                        'reason' => $log->rejected_reason,
                        'from_email' => $log->from_email,
                        'subject' => $log->subject,
                    ],
                ),
            )->execute();
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function outcomeOf(PdfIngestLog $log): string
    {
        return match ($log->status) {
            PdfIngestStatusEnum::ENTITY_CREATED => $log->linked_entity_type . '_created',
            PdfIngestStatusEnum::NEEDS_REVIEW => 'needs_review',
            PdfIngestStatusEnum::ROUTED_TO_AR => 'routed_to_ar',
            PdfIngestStatusEnum::IGNORED_DUPLICATE => 'duplicate',
            PdfIngestStatusEnum::FAILED => 'failed',
            default => 'rejected',
        };
    }

    private function resolveClassifier(): PdfClassifierServiceInterface
    {
        return $this->classifier ?? $this->defaultPdfClassifier();
    }

    private function resolveHasher(): PdfContentHasherInterface
    {
        if ($this->hasher !== null) {
            return $this->hasher;
        }
        if (app()->bound(PdfContentHasherInterface::class)) {
            return app(PdfContentHasherInterface::class);
        }

        return new RemotePdfContentHasherService();
    }
}
