<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Accounting;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Approvals\Enums\ApprovalOriginEnum;
use Kanvas\Approvals\Services\ApprovalOriginService;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\ResolvesCustomerForTool;
use Kanvas\Scribe\Approvals\Enums\OrganizationApproverCustomFieldEnum;
use Kanvas\Scribe\ElectronicInvoicing\Services\EcfIssuanceService;
use Kanvas\Scribe\FxRates\Services\FxRateService;
use Kanvas\Scribe\Invoices\Actions\IssueCreditNoteAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Ledger\Models\Account;
use NeuronAI\Tools\ArrayProperty;
use NeuronAI\Tools\ObjectProperty;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\ToolPropertyInterface;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Spatie\LaravelData\DataCollection;
use Throwable;

/** Issues a standalone AR credit memo (e.g. a rebate) directly in the Kanvas ledger. */
#[AgentTool(name: 'Create AR Credit Memo', category: 'accounting')]
class CreateArCreditMemoTool extends Tool
{
    use HasKanvasContext;
    use ResolvesCustomerForTool;
    use TrackByInputs;

    protected string $name = 'create_ar_credit_memo';

    protected ?string $description = 'Issues a standalone AR credit memo for a customer — e.g. a rebate or a goodwill '
        . 'credit — directly in the Kanvas ledger. It is not tied to any specific invoice: to credit one invoice use '
        . 'draft_credit_note instead. Only call when the user explicitly asks to issue a credit, never on a whim.';

    /**
     * @return array<int, ToolPropertyInterface>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'customer_name',
                type: PropertyType::STRING,
                description: 'Customer name to match (substring), e.g. "Northwind". Always required — never '
                    . 'guess or pick an arbitrary customer; ask the user if it is not clear from context.',
                required: true,
            ),
            new ToolProperty(
                name: 'invoice_number',
                type: PropertyType::STRING,
                description: 'The reference of the credit request (e.g. "Spring Sell-Out Rebate") — used as this credit '
                    . 'memo\'s own document number, never a lookup into an existing invoice. Always required.',
                required: true,
            ),
            new ArrayProperty(
                name: 'lines',
                description: 'One entry per credited item or concept. At least one line is required.',
                required: true,
                items: new ObjectProperty(
                    name: 'line',
                    description: 'A single credit memo line.',
                    properties: [
                        new ToolProperty(
                            name: 'control_account_number',
                            type: PropertyType::STRING,
                            description: 'GL account number to debit, e.g. "41045", when the request names one. Leave it '
                                . 'out otherwise: the company\'s default revenue account is used, as on every other credit note.',
                            required: false,
                        ),
                        new ToolProperty(
                            name: 'amount',
                            type: PropertyType::NUMBER,
                            description: 'The credited amount for this line, a positive number.',
                            required: true,
                        ),
                        new ToolProperty(
                            name: 'description',
                            type: PropertyType::STRING,
                            description: 'Line description, e.g. the product name. Defaults to the account number or the reference.',
                            required: false,
                        ),
                    ],
                ),
            ),
            new ToolProperty(
                name: 'currency',
                type: PropertyType::STRING,
                description: 'Currency code. Defaults to USD.',
                required: false,
            ),
            new ToolProperty(
                name: 'notes',
                type: PropertyType::STRING,
                description: 'Accounting-relevant context from the request\'s own wording that the other fields do not '
                    . 'capture — e.g. why no VAT applies, or an approval statement from the sender. Use the sender\'s '
                    . 'own wording, never invent one. Omit when there is nothing beyond the routine request.',
                required: false,
            ),
        ];
    }

    /**
     * @param array<int, array{control_account_number?: ?string, amount?: float|int|string, description?: string}> $lines
     *
     * @return array<string, mixed>
     */
    public function __invoke(
        string $customer_name,
        string $invoice_number,
        array $lines,
        ?string $currency = null,
        ?string $notes = null,
    ): array {
        return ApprovalOriginService::during(
            ApprovalOriginEnum::AGENT,
            fn (): array => $this->issueCreditMemo(
                $customer_name,
                $invoice_number,
                $lines,
                $currency,
                $notes,
            )
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function issueCreditMemo(
        string $customer_name,
        string $invoice_number,
        array $lines,
        ?string $currency,
        ?string $notes,
    ): array {
        $app = $this->app;
        $company = $this->company;

        // DGII's E34 must reference the e-CF it credits; a standalone rebate memo has none to point at.
        if (new EcfIssuanceService()->issuesEcfFor($company)) {
            return [
                'created' => false,
                'reason' => 'ecf_requires_parent_invoice',
                'message' => 'This company issues electronic invoices (e-CF), and a credit note there must credit a '
                    . 'specific issued invoice. A standalone credit memo cannot be issued; tell the user which '
                    . 'invoice it should reverse instead.',
            ];
        }

        if (trim($customer_name) === '') {
            return [
                'created' => false,
                'reason' => 'customer_name_required',
                'message' => 'A customer_name is required — never pick an arbitrary customer.',
            ];
        }

        $reference = trim($invoice_number);

        if ($reference === '') {
            return [
                'created' => false,
                'reason' => 'invoice_number_required',
                'message' => 'An invoice_number (the reference of the credit request) is required.',
            ];
        }

        if ($lines === []) {
            return [
                'created' => false,
                'reason' => 'lines_required',
                'message' => 'At least one line with an amount is required.',
            ];
        }

        $customer = $this->resolveCustomerOrError(
            $customer_name,
            'Call find_customer to confirm the right customer with the user.',
        );

        if (is_array($customer)) {
            return ['created' => false, ...$customer];
        }

        $customerDisplayName = trim((string) $customer->get(OrganizationApproverCustomFieldEnum::VENDOR_NAME->value, '')) ?: $customer->name;

        $lineData = [];
        foreach ($lines as $line) {
            $amount = (float) ($line['amount'] ?? 0);

            if ($amount <= 0) {
                return [
                    'created' => false,
                    'reason' => 'invalid_line',
                    'message' => 'Every line needs a positive amount.',
                ];
            }

            $accountNumber = Str::trimToNull((string) ($line['control_account_number'] ?? ''));
            $account = $accountNumber === null ? null : $this->resolveAccount($accountNumber);

            if ($accountNumber !== null && $account === null) {
                return [
                    'created' => false,
                    'reason' => 'account_not_found',
                    'message' => "No active GL account with number \"{$accountNumber}\" for this app/company.",
                ];
            }

            $description = Str::trimToNull((string) ($line['description'] ?? ''));

            $lineData[] = new InvoiceLineData(
                description: $description ?? $accountNumber ?? $reference,
                quantity: 1.0,
                unit_price_native: $amount,
                account_id: $account?->getId(),
            );
        }

        $currency = $currency !== null && trim($currency) !== '' ? strtoupper(trim($currency)) : 'USD';
        $actingUser = $this->user;
        $notes = Str::trimToNull($notes);

        try {
            $creditNote = new IssueCreditNoteAction(
                parentInvoice: null,
                data: new InvoiceData(
                    app: $app,
                    company: $company,
                    billable: $customer,
                    lines: new DataCollection(InvoiceLineData::class, $lineData),
                    currency: $currency,
                    fx_rate_to_base: new FxRateService()->rateToLedger(
                        $app,
                        $company,
                        $currency,
                        Carbon::today()
                    ),
                    invoice_number: $reference,
                    notes: "Reference: {$reference}" . ($notes === null ? '' : "\n{$notes}"),
                ),
                billable: $customer,
                user: $actingUser,
            )->execute();
        } catch (Throwable $e) {
            return [
                'created' => false,
                'reason' => 'issue_failed',
                'message' => 'Could not issue the credit memo: ' . $e->getMessage(),
            ];
        }

        return [
            'created' => true,
            'issued' => true,
            'credit_memo_id' => $creditNote->getId(),
            'credit_memo_number' => $creditNote->invoice_number,
            'customer' => $customerDisplayName,
            'amount' => (float) $creditNote->total_native,
            'currency' => $currency,
            'processed_at' => Carbon::now()->toDateTimeString(),
            'next' => 'Credit memo issued in the Kanvas ledger. Any external synchronization is handled by '
                . 'configured workflows. processed_at is the exact time this ran — copy it verbatim when you '
                . 'report it, never invent a timestamp yourself. Use add_invoice_note or attach_invoice_file '
                . 'if you need to attach the request form or manager approval.',
        ];
    }

    private function resolveAccount(string $accountNumber): ?Account
    {
        return Account::activeByNumber($this->app->getId(), $this->company->getId(), $accountNumber);
    }
}
