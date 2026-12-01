<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\Invoices;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\Scribe\Concerns\ReadsLineChanges;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Documents\Services\DocumentPdfService;
use Kanvas\Scribe\Invoices\Actions\AdjustInvoiceLinesAction;
use Kanvas\Scribe\Invoices\Actions\AllocateInvoicePaymentAction;
use Kanvas\Scribe\Invoices\Actions\AmendInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\CorrectIssuedInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\EditDraftInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\IssueCreditNoteAction;
use Kanvas\Scribe\Invoices\Actions\IssueInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\MarkInvoicePaidAction;
use Kanvas\Scribe\Invoices\Actions\UpdateInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\UpdateInvoiceNotesAction;
use Kanvas\Scribe\Invoices\Actions\VoidInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\AmendInvoice as AmendInvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\DataTransferObject\PaymentAdjustment;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentWithholdingTypeEnum;
use Kanvas\Scribe\Payments\Enums\PaymentWriteOffReasonEnum;
use RuntimeException;

class InvoiceMutation
{
    use ReadsLineChanges;
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        return new CreateInvoiceAction(
            data: InvoiceData::from($ctx->app, $ctx->company, $request['input']),
            user: $ctx->user,
        )->execute();
    }

    public function issue(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        if ($invoice->customer_organization_id === null) {
            throw new RuntimeException(
                "Invoice {$invoice->id} has no customer reference set — assign one before issuing."
            );
        }

        /** @var Organization $billable */
        $billable = Organization::getByIdFromCompanyApp(
            (int) $invoice->customer_organization_id,
            $ctx->company,
            $ctx->app,
        );

        return new IssueInvoiceAction(
            invoice: $invoice,
            billable: $billable,
            user: $ctx->user,
        )->execute();
    }

    public function void(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new VoidInvoiceAction(
            invoice: $invoice,
            voidReasonCode: (string) $request['void_reason_code'],
            user: $ctx->user,
        )->execute();
    }

    public function markPaid(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new MarkInvoicePaidAction(
            invoice: $invoice,
            user: $ctx->user,
        )->execute();
    }

    public function allocatePayment(mixed $rootValue, array $request): InvoicePaymentAllocation
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new AllocateInvoicePaymentAction(
            invoice: $invoice,
            amountNative: (float) $input['amount_native'],
            method: isset($input['method']) ? PaymentMethodEnum::from((string) $input['method']) : PaymentMethodEnum::MANUAL,
            cashAccountSubType: isset($input['cash_account_sub_type'])
                ? AccountSubTypeEnum::from((string) $input['cash_account_sub_type'])
                : AccountSubTypeEnum::CASH_CHECKING,
            bankAccountId: isset($input['bank_account_id']) ? (int) $input['bank_account_id'] : null,
            reference: $input['reference'] ?? null,
            user: $ctx->user,
            source: $input['source'] ?? 'kanvas',
            metadata: $input['metadata'] ?? null,
            paidAt: isset($input['paid_at']) ? Carbon::parse((string) $input['paid_at']) : null,
            proof: isset($input['proof_filesystem_id'])
                ? Filesystem::getByIdFromCompanyApp((int) $input['proof_filesystem_id'], $ctx->company, $ctx->app)
                : null,
            adjustments: $this->paymentAdjustments($input),
            keepExcessAsCredit: (bool) ($input['keep_excess_as_credit'] ?? false),
            fxRateToBase: isset($input['fx_rate_to_base']) ? (float) $input['fx_rate_to_base'] : null,
        )->execute();
    }

    public function update(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);
        $data = InvoiceData::from($ctx->app, $ctx->company, $request['input']);

        // An issued e-CF is not edited: UpdateInvoiceAction turns the change into credit and debit notes.
        if (CorrectIssuedInvoiceAction::isLiveEcf($invoice)) {
            return new UpdateInvoiceAction(
                invoice: $invoice,
                data: $data,
                user: $ctx->user,
            )->execute();
        }

        return new EditDraftInvoiceAction(
            invoice: $invoice,
            data: $data,
            user: $ctx->user,
            origin: ApprovalOriginEnum::UI,
        )->execute();
    }

    public function updateNotes(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        return new UpdateInvoiceNotesAction(
            Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app),
            Arr::except($request, 'id'),
        )->execute();
    }

    public function adjustLines(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        return new AdjustInvoiceLinesAction(
            invoice: Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app),
            user: $ctx->user,
            changes: $this->documentLineChanges($request['operations'], $ctx),
            reason: $request['reason'] ?? null,
        )->execute();
    }

    public function issueCreditNote(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();

        /** @var Invoice $parent */
        $parent = Invoice::getByIdFromCompanyApp((int) $request['parent_invoice_id'], $ctx->company, $ctx->app);

        return new IssueCreditNoteAction(
            parentInvoice: $parent,
            data: InvoiceData::from($ctx->app, $ctx->company, $request['input']),
            user: $ctx->user,
        )->execute();
    }

    public function amend(mixed $rootValue, array $request): Invoice
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new AmendInvoiceAction(
            invoice: $invoice,
            data: new AmendInvoiceData(
                reason: (string) $input['reason'],
                due_date: isset($input['due_date']) ? Carbon::parse((string) $input['due_date']) : null,
                expected_payment_date: isset($input['expected_payment_date'])
                    ? Carbon::parse((string) $input['expected_payment_date'])
                    : null,
                net_terms_days: isset($input['net_terms_days']) ? (int) $input['net_terms_days'] : null,
                notes: $input['notes'] ?? null,
                internal_notes: $input['internal_notes'] ?? null,
                terms: $input['terms'] ?? null,
                regional_compliance: $input['regional_compliance'] ?? null,
                external_id: $input['external_id'] ?? null,
                external_url: $input['external_url'] ?? null,
                metadata: $input['metadata'] ?? null,
            ),
            user: $ctx->user,
        )->execute();
    }

    public function generatePdf(mixed $rootValue, array $request): Filesystem
    {
        $ctx = $this->actingContext();

        /** @var Invoice $invoice */
        $invoice = Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new DocumentPdfService($invoice, $request['template_name'] ?? null)->generate($ctx->user);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<PaymentAdjustment>
     */
    private function paymentAdjustments(array $input): array
    {
        $adjustments = array_map(
            static fn (array $withholding): PaymentAdjustment => PaymentAdjustment::withholding(
                PaymentWithholdingTypeEnum::from((string) $withholding['type']),
                (float) $withholding['amount_native']
            ),
            $input['withholdings'] ?? []
        );

        if (isset($input['write_off'])) {
            $adjustments[] = PaymentAdjustment::writeOff(
                PaymentWriteOffReasonEnum::from((string) $input['write_off']['reason']),
                (float) $input['write_off']['amount_native']
            );
        }

        return $adjustments;
    }
}
