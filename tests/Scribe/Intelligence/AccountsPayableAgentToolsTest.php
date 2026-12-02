<?php

declare(strict_types=1);

namespace Tests\Scribe\Intelligence;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kanvas\Guild\Organizations\Actions\AddApproverToOrganizationAction;
use Kanvas\Guild\Organizations\Actions\ImportVendorApproversFromRowsAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\AgentRuntime\Enums\AgentChannelTokenEnum;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Accounting\AccountsPayableAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AddBillNoteTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AddOrganizationApproverTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApplyApPaymentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApprovePendingItemTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AttachBillFileTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\CreateApBillTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindBillTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindPurchaseOrderTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindVendorTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ImportVendorApproversTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ListGlAccountsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ListOpenBillsTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ListOpenPurchaseOrdersTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\MatchBillsForPaymentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\QueryApAgingTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ResendBillAttachmentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\VoidApBillTool;
use Kanvas\Scribe\Approvals\Enums\ApprovalAttachmentFieldEnum;
use Kanvas\Scribe\Approvals\Enums\ApprovalConfigurationEnum;
use Kanvas\Scribe\Approvals\Enums\ApprovalCustomFieldEnum;
use Kanvas\Scribe\Approvals\Enums\OrganizationApproverCustomFieldEnum;
use Kanvas\Scribe\Bills\Actions\CreateBillAction;
use Kanvas\Scribe\Bills\Actions\ReceiveBillAction;
use Kanvas\Scribe\Bills\DataTransferObject\Bill as BillData;
use Kanvas\Scribe\Bills\DataTransferObject\BillLine as BillLineData;
use Kanvas\Scribe\Bills\DataTransferObject\ExpenseAccountCoding;
use Kanvas\Scribe\Bills\Enums\BillDocumentStatusEnum;
use Kanvas\Scribe\Bills\Enums\PaymentStatusHintEnum;
use Kanvas\Scribe\Bills\Enums\VendorCustomFieldEnum;
use Kanvas\Scribe\Bills\Exceptions\DuplicateBillNumberException;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Bills\Services\BillAddresseeService;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\PdfIngest\Enums\PdfExtractionCustomFieldEnum;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrder;
use Kanvas\Scribe\Purchasing\Models\PurchaseOrderLine;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\DataCollection;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\AssertsToolRunKeys;

class AccountsPayableAgentToolsTest extends ScribeTestCase
{
    use AssertsToolRunKeys;

    private function receiveOpenBill(Organization $vendor, float $amount, string $dueDate): void
    {
        $bill = new CreateBillAction(
            new BillData(
                app: $this->kanvasApp,
                company: $this->company,
                vendor: $vendor,
                lines: new DataCollection(BillLineData::class, [
                    new BillLineData(
                        description: 'Materials',
                        quantity: 1,
                        unit_price_native: $amount,
                        expense_account_id: $this->accountIdBySubType(AccountSubTypeEnum::TRAVEL_AND_MEALS),
                    ),
                ]),
                currency: 'USD',
                fx_rate_to_base: 1.0,
                bill_date: Carbon::parse('2026-06-01'),
                due_date: Carbon::parse($dueDate),
            ),
            static::$cachedUser,
        )->execute();

        new ReceiveBillAction($bill, $vendor, static::$cachedUser)->execute();
    }

    private function accountCode(AccountSubTypeEnum $subType): string
    {
        return (string) Account::query()->whereKey($this->accountIdBySubType($subType))->value('account_number');
    }

    private function receivedBill(string $vendorName): Bill
    {
        $vendor = $this->seedTestOrganization($vendorName);
        $this->receiveOpenBill($vendor, 300.0, '2026-06-20');

        return Bill::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->latest('id')
            ->firstOrFail();
    }

    public function test_match_bills_for_payment_flags_the_exact_bill(): void
    {
        $vendor = $this->seedTestOrganization('Globex Supply');
        $this->receiveOpenBill($vendor, 800.0, '2026-06-20');

        $result = new MatchBillsForPaymentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(vendor: 'Globex Supply', amount: 800.0);

        $this->assertNotEmpty($result['open_bills']);
        $this->assertSame(800.0, (float) $result['total_open']);
        $this->assertNotNull($result['exact_match']);
    }

    public function test_ap_aging_and_open_bills_tools_report_owed_amounts(): void
    {
        $vendor = $this->seedTestOrganization('Globex Supply');
        $this->receiveOpenBill($vendor, 800.0, '2026-05-20'); // overdue

        $aging = new QueryApAgingTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(as_of: '2026-06-01');
        $this->assertGreaterThanOrEqual(800.0, (float) $aging['grand_total']);
        $this->assertGreaterThanOrEqual(1, (int) $aging['vendor_count']);

        $open = new ListOpenBillsTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke();
        $this->assertGreaterThanOrEqual(1, (int) $open['count']);
        $this->assertGreaterThanOrEqual(800.0, (float) $open['total_balance_due']);
    }

    public function test_list_open_purchase_orders_tool_returns_open_pos(): void
    {
        $vendor = $this->seedTestOrganization('Open PO Vendor');
        $po = PurchaseOrder::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'order_type' => 'RO',
            'order_number' => 'PO900',
            'vendor_organization_id' => $vendor->getId(),
            'vendor_code' => 'V0000505',
            'status' => 'N',
            'currency' => 'USD',
            'order_total' => 1000,
            'source' => 'acumatica',
        ]);
        PurchaseOrderLine::create([
            'purchase_order_id' => $po->id,
            'line_number' => 1,
            'sku' => 'RL-KP336',
            'description' => 'Cooler',
            'open_qty' => 5,
            'unit_cost' => 200,
        ]);

        $result = new ListOpenPurchaseOrdersTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(vendor_organization_id: $vendor->getId());

        $this->assertSame(1, (int) $result['count']);
        $this->assertSame('PO900', $result['purchase_orders'][0]['order_number']);
        $this->assertSame(1, (int) $result['purchase_orders'][0]['open_line_count']);
    }

    public function test_find_vendor_tool_returns_native_organization_candidates(): void
    {
        $vendor = $this->seedTestOrganization('Globex Supply');

        $result = new FindVendorTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(name: 'Globex Supply Co');

        $this->assertGreaterThanOrEqual(1, (int) $result['count']);
        $this->assertSame($vendor->getId(), $result['vendors'][0]['organization_id']);
        $this->assertArrayNotHasKey('acumatica_vendor_code', $result['vendors'][0]);
    }

    public function test_find_purchase_order_returns_full_detail_or_not_found(): void
    {
        $po = PurchaseOrder::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'order_type' => 'RO',
            'order_number' => 'PO4242',
            'vendor_organization_id' => $this->seedTestOrganization('PO Detail Vendor')->getId(),
            'vendor_code' => 'V0000505',
            'status' => 'N',
            'currency' => 'USD',
            'order_total' => 1200,
            'source' => 'acumatica',
        ]);
        PurchaseOrderLine::create([
            'purchase_order_id' => $po->id,
            'line_number' => 1,
            'sku' => 'RL-KP336',
            'description' => 'Cooler',
            'open_qty' => 6,
            'unit_cost' => 200,
        ]);

        $found = new FindPurchaseOrderTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(order_number: 'PO4242');
        $this->assertTrue($found['found']);
        $this->assertNotEmpty($found['vendor_organization_id']);
        $this->assertCount(1, $found['lines']);
        $this->assertSame('RL-KP336', $found['lines'][0]['sku']);

        $missing = new FindPurchaseOrderTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(order_number: 'DOES-NOT-EXIST');
        $this->assertFalse($missing['found']);
    }

    public function test_find_bill_returns_full_detail(): void
    {
        $vendor = $this->seedTestOrganization('Globex Supply');
        $this->receiveOpenBill($vendor, 640.0, '2026-06-20');

        $bill = Bill::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->latest('id')
            ->first();

        $result = new FindBillTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(bill_number: (string) $bill->bill_number);

        $this->assertTrue($result['found']);
        $this->assertSame('received', $result['document_status']);
        $this->assertSame(640.0, (float) $result['balance_due_native']);
        $this->assertNotEmpty($result['lines']);
    }

    public function test_find_bill_names_the_vendor_of_a_bill_that_has_no_name_snapshot_yet(): void
    {
        $bill = $this->receivedBill('Snapshotless Supply');
        $bill->vendor_display_name = null;
        $bill->saveOrFail();

        $result = new FindBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_number: (string) $bill->bill_number);

        $this->assertSame('Snapshotless Supply', $result['vendor']);
    }

    public function test_add_bill_note_reports_not_found_for_unknown_bill(): void
    {
        $result = new AddBillNoteTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: 999999999, note: 'Called vendor.');

        $this->assertFalse($result['note_added']);
        $this->assertSame('bill_not_found', $result['reason']);
    }

    public function test_void_ap_bill_reverses_it_in_the_kanvas_ledger(): void
    {
        $bill = $this->receivedBill('Void AP Vendor');

        $result = new VoidApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId(), reason_code: 'requested_by_user');

        $this->assertTrue($result['voided']);
        $this->assertSame($bill->getId(), $result['bill_id']);
        $this->assertSame(BillDocumentStatusEnum::VOIDED->value, $result['document_status']);
        $this->assertSame(BillDocumentStatusEnum::VOIDED, $bill->fresh()->document_status);
    }

    public function test_add_bill_note_updates_the_kanvas_ledger_without_an_external_reference(): void
    {
        $bill = $this->receivedBill('Globex Supply');

        $result = new AddBillNoteTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId(), note: 'Called vendor.');

        $this->assertTrue($result['note_added']);
        $this->assertStringContainsString('Called vendor.', $bill->fresh()->internal_notes);
    }

    public function test_attach_bill_file_reports_not_found_for_unknown_bill(): void
    {
        $result = new AttachBillFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: 999999999, file_url: 'https://example.test/invoice.pdf');

        $this->assertFalse($result['file_attached']);
        $this->assertSame('bill_not_found', $result['reason']);
    }

    public function test_attach_bill_file_attaches_natively_without_an_external_reference(): void
    {
        $bill = $this->receivedBill('Globex Supply');

        $file = $this->createFilesystemRow(url: 'https://cdn.example.test/invoice.pdf', name: 'invoice.pdf');
        $result = new AttachBillFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId(), filesystem_id: $file->getId());

        $this->assertTrue($result['file_attached']);
        $this->assertSame($file->getId(), $bill->fresh()->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value)->filesystem->getId());
    }

    public function test_create_ap_bill_refuses_an_invoice_addressed_to_another_company_until_the_person_answers(): void
    {
        $this->seedTestOrganization('Scale Inference Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);
        $tool = new CreateApBillTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);
        $bill = fn (array $extra): array => $tool->__invoke(...[
            'vendor_name' => 'Scale Inference Corp',
            'amount' => 800.0,
            'gl_account_number' => $accountCode,
            'memo' => 'Services for Art Waves',
            'invoice_number' => 'SI-' . uniqid(),
            'billed_to' => 'Kyanvasu, Inc.',
            ...$extra,
        ]);

        $refused = $bill([]);

        $this->assertFalse($refused['created']);
        $this->assertSame('billed_to_other_company', $refused['reason']);
        $this->assertStringContainsString('Nothing was created', $refused['message']);

        $booked = $bill(['book_anyway' => true]);
        $this->assertTrue($booked['created']);

        // The agent can set the flag without asking, so it changes nothing about the company: the mismatch rides on
        // the bill and its approval request, for the person who approves it.
        $claimed = $bill(['billed_to_is_this_company' => true]);
        $this->assertTrue($claimed['created']);
        $this->assertNull($this->company->get(BillAddresseeService::BILLING_NAMES_SETTING), 'no name learned from the agent');
        $claimedBill = Bill::getById($claimed['bill_id']);
        $this->assertSame('Kyanvasu, Inc.', $claimedBill->metadata[BillAddresseeService::METADATA_KEY]['billed_to']);
        $this->assertSame(BillAddresseeService::CLAIMED_SAME_COMPANY, $claimedBill->metadata[BillAddresseeService::METADATA_KEY]['claimed']);
        $request = $claimedBill->pendingApproval();
        if ($request !== null) {
            $this->assertSame('Kyanvasu, Inc.', $request->payload['addressee_mismatch']['billed_to'] ?? null, 'the approver sees it');
        }

        $addressedHere = $bill(['billed_to' => $this->company->name]);
        $this->assertTrue($addressedHere['created'], 'an invoice addressed to this company books without a question');
    }

    /** Bill 20394: the agent passed its own company as billed_to on an invoice addressed to a person, and booked it. */
    public function test_create_ap_bill_takes_the_addressee_from_the_attached_invoice_not_from_the_model(): void
    {
        $this->seedTestOrganization('Claro Telecom Co');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);
        $pdf = $this->createFilesystemRow();
        $pdf->set(PdfExtractionCustomFieldEnum::EXTRACTED->value, [
            'document_type' => 'vendor_invoice',
            'extracted' => ['bill_to_name' => 'Maximo Castro Pou', 'bill_to_tax_id' => '048-0076249-6'],
        ]);
        $tool = new CreateApBillTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);
        $bill = fn (array $extra): array => $tool->__invoke(...[
            'vendor_name' => 'Claro Telecom Co',
            'amount' => 3334.19,
            'gl_account_number' => $accountCode,
            'memo' => 'Telefonia',
            'invoice_number' => 'E32-' . uniqid(),
            'billed_to' => (string) $this->company->name,
            'source_attachment_filesystem_id' => $pdf->getId(),
            ...$extra,
        ]);

        $refused = $bill([]);
        $this->assertFalse($refused['created'], json_encode($refused));
        $this->assertSame('billed_to_other_company', $refused['reason']);
        $this->assertSame('Maximo Castro Pou', $refused['billed_to'], 'the file wins over the model');

        $claimed = $bill(['billed_to_is_this_company' => true]);
        $this->assertTrue($claimed['created'], json_encode($claimed));
        $this->assertSame(
            'Maximo Castro Pou',
            Bill::getById($claimed['bill_id'])->metadata[BillAddresseeService::METADATA_KEY]['billed_to'],
            'the approver sees who the invoice was really addressed to',
        );
    }

    public function test_create_ap_bill_requires_an_invoice_number(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 2500.0,
                gl_account_number: $accountCode,
                memo: 'Community Building & Management Services',
                invoice_number: '',
            );

        $this->assertFalse($result['created']);
        $this->assertSame('invoice_number_required', $result['reason']);
    }

    public function test_create_ap_bill_uses_the_vendor_invoice_number_and_resolves_subaccount(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 2500.0,
                gl_account_number: $accountCode,
                memo: 'Community Building & Management Services',
                invoice_number: '1498',
                subaccount: 'BB-0G-M1',
            );

        /** @var Bill $bill */
        $bill = Bill::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->latest('id')
            ->first();

        $this->assertSame('1498', $bill->bill_number);
        $this->assertSame('BB-0G-M1', $bill->lines->first()->subaccount->sub_code);
    }

    /** Bill 20044: a Sentry invoice dated 2026-09-14 was booked today, every line on Bank Fees copied from another bill. */
    public function test_create_ap_bill_is_dated_by_the_invoice_and_codes_uncoded_lines_from_the_vendor(): void
    {
        $vendor = $this->seedTestOrganization('Sentry Tools Co');
        $softwareId = $this->accountIdBySubType(AccountSubTypeEnum::SOFTWARE_SUBSCRIPTIONS);
        $softwareCode = $this->accountCode(AccountSubTypeEnum::SOFTWARE_SUBSCRIPTIONS);
        $vendor->set(VendorCustomFieldEnum::DEFAULT_EXPENSE_ACCOUNT->value, $softwareCode);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Sentry Tools Co',
                memo: 'Team subscription',
                invoice_number: 'SENTRY-0914',
                lines: [
                    ['description' => 'Subscription to Team', 'amount' => 29.0],
                    ['description' => 'Pay-as-you-go errors', 'amount' => 48.08],
                ],
                invoice_date: '2026-09-14',
                due_date: '2026-09-14',
            );

        $this->assertTrue($result['created'], json_encode($result));
        $this->assertSame('2026-09-14', $result['bill_date']);
        $this->assertSame($softwareCode, $result['gl_account']);
        $this->assertSame(ExpenseAccountCoding::VENDOR, $result['gl_coding']['source']);
        $this->assertSame([$softwareCode, $softwareCode], array_column($result['lines'], 'gl_account_number'));
        $this->assertArrayNotHasKey('coding_note', $result, 'a vendor default is not an AI guess');

        $bill = Bill::query()->where('id', $result['bill_id'])->firstOrFail();
        $this->assertSame('2026-09-14', $bill->bill_date->toDateString());
        $this->assertSame([$softwareId, $softwareId], $bill->lines->pluck('expense_account_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_create_ap_bill_refuses_a_paid_card_receipt_and_flags_an_invoice_paid_otherwise(): void
    {
        $this->seedTestOrganization('Paid Up Co');
        $code = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);
        $tool = new CreateApBillTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $refused = $tool->__invoke(
            vendor_name: 'Paid Up Co',
            memo: 'Card receipt',
            invoice_number: 'CARD-1',
            amount: 50.0,
            gl_account_number: $code,
            payment_status_hint: 'paid',
            payment_method_hint: 'credit_card',
        );
        $this->assertFalse($refused['created']);
        $this->assertSame('paid_by_card', $refused['reason']);
        $this->assertStringContainsString('record_company_card_expense', $refused['message']);
        $this->assertSame(0, Bill::query()->where('companies_id', $this->company->getId())->where('bill_number', 'CARD-1')->count());

        $flagged = $tool->__invoke(
            vendor_name: 'Paid Up Co',
            memo: 'Wired already',
            invoice_number: 'WIRE-1',
            amount: 50.0,
            gl_account_number: $code,
            payment_status_hint: 'paid',
            payment_method_hint: 'bank_transfer',
        );
        $this->assertTrue($flagged['created'], json_encode($flagged));
        $this->assertSame('paid', $flagged['payment_status_hint']);
        $this->assertStringContainsString('already paid', $flagged['payment_note']);
        $this->assertSame(PaymentStatusHintEnum::PAID, Bill::query()->where('id', $flagged['bill_id'])->firstOrFail()->payment_status_hint);

        $badDate = $tool->__invoke(
            vendor_name: 'Paid Up Co',
            memo: 'Bad date',
            invoice_number: 'BAD-DATE',
            amount: 10.0,
            gl_account_number: $code,
            invoice_date: '2026-02-30',
        );
        $this->assertSame('invalid_invoice_date', $badDate['reason']);
    }

    public function test_list_gl_accounts_shows_the_chart_the_agent_codes_against(): void
    {
        $softwareCode = $this->accountCode(AccountSubTypeEnum::SOFTWARE_SUBSCRIPTIONS);
        $tool = new ListGlAccountsTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $expense = $tool->__invoke(type: 'expense');
        $this->assertTrue($expense['success']);
        $this->assertContains($softwareCode, array_column($expense['accounts'], 'account_number'));
        $this->assertSame(['expense'], array_values(array_unique(array_column($expense['accounts'], 'type'))));

        $searched = $tool->__invoke(search: $softwareCode);
        $this->assertSame([$softwareCode], array_column($searched['accounts'], 'account_number'));

        $this->assertSame(ToolOutcomeEnum::INVALID_ARGS->value, $tool->__invoke(type: 'bogus')['outcome']);
    }

    public function test_create_ap_bill_with_approve_immediately_false_submits_for_native_approval(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 750.0,
                gl_account_number: $accountCode,
                memo: 'Pending flow test',
                invoice_number: 'PEND-1',
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertSame('pending_approval', $result['document_status']);
        $this->assertSame(750.0, (float) $result['remaining_balance']);
        $this->assertArrayNotHasKey('bill_ref', $result);
        $this->assertArrayNotHasKey('acumatica_bill_id', $result);

        $bill = Bill::query()->where('id', $result['bill_id'])->first();
        $this->assertSame(BillDocumentStatusEnum::PENDING_APPROVAL, $bill->document_status);
    }

    /** KANVAS-ECOSYSTEM-65K: a re-sent invoice failed the whole chat turn on the unique index and paged Sentry. */
    public function test_create_ap_bill_reports_an_already_recorded_invoice_instead_of_throwing(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $createInvoice = fn (): array => new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 2600.0,
                gl_account_number: $accountCode,
                memo: 'Freight',
                invoice_number: 'TC2609051',
                approve_immediately: false,
            );

        $first = $createInvoice();
        $second = $createInvoice();

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame('duplicate_invoice', $second['reason']);
        $this->assertSame($first['bill_id'], $second['bill_id']);
        $this->assertStringNotContainsString('SQLSTATE', $second['message']);
        $this->assertSame(1, Bill::query()
            ->where('companies_id', $this->company->getId())
            ->where('bill_number', 'TC2609051')
            ->count());
    }

    public function test_a_deleted_bill_still_holds_its_invoice_number(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $createInvoice = fn (): array => new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 100.0,
                gl_account_number: $accountCode,
                memo: 'Freight',
                invoice_number: 'DEL-1',
                approve_immediately: false,
            );

        $first = $createInvoice();
        Bill::query()->where('id', $first['bill_id'])->first()->delete();

        $second = $createInvoice();

        $this->assertSame('duplicate_invoice', $second['reason']);
        $this->assertTrue($second['is_deleted']);
    }

    public function test_the_same_invoice_number_typed_with_other_punctuation_or_case_is_a_duplicate(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $createInvoice = fn (string $number): array => new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 100.0,
                gl_account_number: $accountCode,
                memo: 'Freight',
                invoice_number: $number,
                approve_immediately: false,
            );

        $first = $createInvoice('INV-0042');

        foreach (['inv 0042', 'INV0042', 'Inv/0042.'] as $variant) {
            $again = $createInvoice($variant);

            $this->assertFalse($again['created'], $variant);
            $this->assertSame('duplicate_invoice', $again['reason'], $variant);
            $this->assertSame($first['bill_id'], $again['bill_id'], $variant);
        }

        $this->assertTrue($createInvoice('INV-0043')['created']);
        $this->assertTrue($createInvoice('INV-É0042')['created'], 'An accented letter is part of the number, not punctuation.');
    }

    public function test_a_duplicate_bill_number_is_client_safe_and_not_reported(): void
    {
        $vendor = $this->seedTestOrganization('Windwalk Games Corp');
        $createBill = fn (): Bill => new CreateBillAction(
            new BillData(
                app: $this->kanvasApp,
                company: $this->company,
                vendor: $vendor,
                lines: new DataCollection(BillLineData::class, [
                    new BillLineData(
                        description: 'Materials',
                        quantity: 1,
                        unit_price_native: 10.0,
                        expense_account_id: $this->accountIdBySubType(AccountSubTypeEnum::TRAVEL_AND_MEALS),
                    ),
                ]),
                currency: 'USD',
                fx_rate_to_base: 1.0,
                bill_number: 'GQL-1',
            ),
            static::$cachedUser,
        )->execute();

        $existing = $createBill();
        Log::spy();

        try {
            $createBill();
            $this->fail('Expected a DuplicateBillNumberException.');
        } catch (DuplicateBillNumberException $e) {
            $this->assertTrue($e->isClientSafe());
            $this->assertInstanceOf(ShouldntReport::class, $e);
            $this->assertSame($existing->getId(), $e->existing?->getId());
        }

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $context['existing_bill_id'] === $existing->getId());
    }

    public function test_create_ap_bill_reports_the_approver_sheets_vendor_spelling_not_the_organizations_own_name(): void
    {
        $vendor = $this->seedTestOrganization('GmbH-PENNER + PARTNER GBR');
        $vendor->set(OrganizationApproverCustomFieldEnum::VENDOR_NAME->value, 'Penner + Partner WP StB mbB');
        $vendor->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, 'fanny.peng@example.test');

        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Penner + Partner WP StB mbB',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Display name test',
                invoice_number: 'DISP-1',
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertSame('Penner + Partner WP StB mbB', $result['vendor']);
        $this->assertSame('', $result['approved_by_flag']);
    }

    public function test_create_ap_bill_flags_the_sheet_row_when_the_vendor_has_no_approver_configured(): void
    {
        $this->seedTestOrganization('No Approver Vendor Corp');

        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'No Approver Vendor Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'No approver test',
                invoice_number: 'NOAPP-1',
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);

        // The flag follows the real approval request: a vendor without its own approver can still be routed by
        // the policy (to the default approver), and saying "nobody was notified" then is false.
        $request = Bill::getById($result['bill_id'])->pendingApproval();
        $routed = $request !== null && ! $request->isUnassigned();
        $this->assertSame($routed || $request === null ? '' : 'NOT IN APPROVER LIST', $result['approved_by_flag']);
        $this->assertSame($routed, str_contains($result['next'], 'the approver was notified'));
    }

    public function test_create_ap_bill_treats_an_explicit_null_approve_immediately_flag_as_the_default(): void
    {
        // The LLM may send null for an omitted optional boolean, so normalize it before branching.
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 2500.0,
                gl_account_number: $accountCode,
                memo: 'Null approval flag test',
                invoice_number: 'NULLFLAG-1',
                approve_immediately: null,
            );

        $this->assertTrue($result['created']);
        $this->assertSame('pending_approval', $result['document_status'], 'The default is submit for approval, never approve.');
    }

    public function test_create_ap_bill_passes_the_due_date_through(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Due date test',
                invoice_number: 'DUEDATE-1',
                due_date: '2026-10-15',
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);
        $bill = Bill::query()->where('id', $result['bill_id'])->firstOrFail();
        $this->assertSame('2026-10-15', $bill->due_date->toDateString());
    }

    public function test_create_ap_bill_refuses_a_due_date_it_cannot_read(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Due date test',
                invoice_number: 'DUEDATE-2',
                due_date: '2026-02-30',
            );

        $this->assertFalse($result['created']);
        $this->assertSame('invalid_due_date', $result['reason'], 'Carbon::parse() would have rolled it over to March 2');
        $this->assertSame(0, Bill::query()->where('bill_number', 'DUEDATE-2')->count());
    }

    public function test_create_ap_bill_supports_multiple_lines_without_combining_them(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $travelAccount = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);
        $officeAccount = $this->accountCode(AccountSubTypeEnum::OFFICE_SUPPLIES);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                memo: 'Multi-line invoice',
                invoice_number: 'MULTILINE-1',
                lines: [
                    ['gl_account_number' => $travelAccount, 'amount' => 100.0, 'description' => 'Flight'],
                    ['gl_account_number' => $officeAccount, 'amount' => 25.0, 'description' => 'Paper'],
                ],
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertSame(125.0, (float) $result['amount']);
        $this->assertCount(2, $result['lines']);

        $bill = Bill::query()->where('id', $result['bill_id'])->firstOrFail();
        $this->assertCount(2, $bill->lines);
        $this->assertSame(125.0, (float) $bill->total_native);
    }

    public function test_create_ap_bill_keeps_a_lines_quantity_unit_price_and_sku(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $officeAccount = $this->accountCode(AccountSubTypeEnum::OFFICE_SUPPLIES);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                memo: 'Priced lines',
                invoice_number: 'PRICED-1',
                lines: [
                    [
                        'gl_account_number' => $officeAccount,
                        'description' => 'Paper',
                        'quantity' => 10,
                        'unit_price' => 2.5,
                        'sku' => 'PAPER-A4',
                    ],
                    ['gl_account_number' => $officeAccount, 'description' => 'Delivery', 'amount' => 5.0],
                ],
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertSame(30.0, (float) $result['amount']);

        $lines = Bill::query()->where('id', $result['bill_id'])->firstOrFail()->lines()->orderBy('sort_order')->get();
        $this->assertSame(10.0, (float) $lines[0]->quantity);
        $this->assertSame(2.5, (float) $lines[0]->unit_price_native);
        $this->assertSame('PAPER-A4', $lines[0]->sku);
        $this->assertSame(1.0, (float) $lines[1]->quantity);
        $this->assertSame(5.0, (float) $lines[1]->unit_price_native);
    }

    public function test_create_ap_bill_refuses_a_line_whose_quantity_price_and_amount_disagree(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $officeAccount = $this->accountCode(AccountSubTypeEnum::OFFICE_SUPPLIES);
        $tool = new CreateApBillTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);
        $lines = [
            'quantity without a price' => ['quantity' => 10],
            'price without a quantity' => ['unit_price' => 2.5],
            'amount that is not quantity times price' => ['quantity' => 10, 'unit_price' => 2.5, 'amount' => 30.0],
        ];

        foreach ($lines as $case => $line) {
            $result = $tool->__invoke(
                vendor_name: 'Windwalk Games Corp',
                memo: 'Bad line',
                invoice_number: 'BAD-' . md5($case),
                lines: [['gl_account_number' => $officeAccount, 'description' => 'Paper', ...$line]],
                approve_immediately: false,
            );

            $this->assertFalse($result['created'], $case);
            $this->assertSame('line_invalid', $result['reason'], $case);
        }
    }

    public function test_create_ap_bill_reports_account_not_found_for_an_invalid_line(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $travelAccount = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                memo: 'Multi-line invoice with a bad line',
                invoice_number: 'MULTILINE-2',
                lines: [
                    ['gl_account_number' => $travelAccount, 'amount' => 100.0],
                    ['gl_account_number' => 'DOES-NOT-EXIST', 'amount' => 25.0],
                ],
                approve_immediately: false,
            );

        $this->assertFalse($result['created']);
        $this->assertSame('account_not_found', $result['reason']);
    }

    public function test_create_ap_bill_requires_either_lines_or_amount_and_gl_account(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                memo: 'Neither lines nor amount',
                invoice_number: 'NOLINES-1',
                approve_immediately: false,
            );

        $this->assertFalse($result['created']);
        $this->assertSame('lines_or_amount_required', $result['reason']);
    }

    public function test_create_ap_bill_flags_a_missing_attachment_when_a_source_email_is_given(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Missing attachment test',
                invoice_number: 'NOATTACH-1',
                approve_immediately: false,
                source_email_message_id: 'MSG_NOATTACH_1',
            );

        $this->assertTrue($result['created']);
        $this->assertArrayHasKey('attachment_warning', $result);
    }

    public function test_create_ap_bill_does_not_flag_a_missing_attachment_without_a_source_email(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $result = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Manual entry, no email',
                invoice_number: 'MANUAL-1',
                approve_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertArrayNotHasKey('attachment_warning', $result);
    }

    public function test_create_ap_bill_attaches_the_invoice_pdf_via_filesystem_not_a_custom_field(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $pdf = $this->createFilesystemRow(
            url: 'https://cdn.example.test/invoice-filesystem-check.pdf',
            name: 'invoice-filesystem-check.pdf',
        );

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Filesystem attachment test',
                invoice_number: 'FSATTACH-1',
                approve_immediately: false,
                source_attachment_filesystem_id: $pdf->getId(),
            );

        $bill = Bill::query()->where('id', $created['bill_id'])->first();

        $this->assertSame('', (string) $bill->get(ApprovalCustomFieldEnum::SOURCE_ATTACHMENT_URL->value, ''));
        $fileEntity = $bill->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value);
        $this->assertNotNull($fileEntity);
        $this->assertSame($pdf->getId(), $fileEntity->filesystem->getId());
        $this->assertSame('https://cdn.example.test/invoice-filesystem-check.pdf', $fileEntity->filesystem->url);
    }

    public function test_attach_bill_file_accepts_a_filesystem_id_someone_handed_the_agent(): void
    {
        $bill = $this->receivedBill('Globex Supply');
        $pdf = $this->createFilesystemRow(
            url: 'https://cdn.example.test/handed-to-agent.pdf',
            name: 'handed-to-agent.pdf',
        );

        $result = new AttachBillFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId(), filesystem_id: $pdf->getId());

        $this->assertTrue($result['file_attached']);
        $this->assertSame('handed-to-agent.pdf', $result['file_name']);

        $stored = $bill->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value);
        $this->assertNotNull($stored);
        $this->assertSame($pdf->getId(), $stored->filesystem->getId());
    }

    public function test_attach_bill_file_reports_an_unknown_filesystem_id_instead_of_attaching(): void
    {
        $bill = $this->receivedBill('Globex Supply');

        $result = new AttachBillFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId(), filesystem_id: 999999999);

        $this->assertFalse($result['file_attached']);
        $this->assertSame('file_not_found', $result['reason']);
        $this->assertNull($bill->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value));
    }

    public function test_attach_bill_file_requires_a_filesystem_id_or_a_url(): void
    {
        $bill = $this->receivedBill('Globex Supply');

        $result = new AttachBillFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId());

        $this->assertFalse($result['file_attached']);
        $this->assertSame('no_file_given', $result['reason']);
    }

    /**
     * Every attachment sharing one field_name means the second document silently replaces the first —
     * and the approval flow reads that slot back as "the invoice", so a W-9 would be resent as the bill.
     */
    public function test_attach_bill_file_keeps_a_second_document_beside_the_source_invoice_pdf(): void
    {
        $bill = $this->receivedBill('Globex Supply');
        $invoicePdf = $this->createFilesystemRow(url: 'https://cdn.example.test/the-invoice.pdf', name: 'the-invoice.pdf');
        $w9 = $this->createFilesystemRow(url: 'https://cdn.example.test/vendor-w9.pdf', name: 'vendor-w9.pdf');

        $tool = new AttachBillFileTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $tool->__invoke(bill_id: $bill->getId(), filesystem_id: $invoicePdf->getId());
        $tool->__invoke(bill_id: $bill->getId(), filesystem_id: $w9->getId(), field_name: 'w9');

        $this->assertSame(
            $invoicePdf->getId(),
            $bill->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value)->filesystem->getId(),
        );
        $this->assertSame($w9->getId(), $bill->getFileByName('w9')->filesystem->getId());
    }

    /**
     * Every bill created before the Filesystem cutover carries its invoice PDF as the two legacy
     * custom fields, and nothing backfilled them. If ReadsApprovalSourceFields' fallback regresses,
     * those records silently lose their attachment from the approval flow — no error, just a DM with
     * no PDF. This is the only test standing between that and production.
     */
    public function test_a_pre_cutover_bill_still_resolves_its_legacy_custom_field_attachment(): void
    {
        $vendor = $this->seedTestOrganization('Legacy Fallback Vendor');
        $vendor->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);
        $this->receiveOpenBill($vendor, 300.0, '2026-06-20');

        /** @var Bill $bill */
        $bill = Bill::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->latest('id')
            ->first();

        // Exactly the shape a pre-cutover record has: custom fields set, no Filesystem attachment.
        $bill->set(ApprovalCustomFieldEnum::SOURCE_ATTACHMENT_URL->value, 'https://cdn.example.test/legacy.pdf');
        $bill->set(ApprovalCustomFieldEnum::SOURCE_ATTACHMENT_FILENAME->value, 'legacy.pdf');
        $this->assertNull($bill->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value));

        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['name' => 'Apex Legacy', 'user_id' => static::$cachedUser->getId()]);
        $agent->set(AgentChannelTokenEnum::SLACK_BOT_TOKEN->value, 'xoxb-test-token');
        $originalNotifierAgentId = $this->kanvasApp->get(ApprovalConfigurationEnum::SLACK_NOTIFIER_AGENT_ID->value);
        $this->kanvasApp->set(ApprovalConfigurationEnum::SLACK_NOTIFIER_AGENT_ID->value, (string) $agent->getId());

        try {
            $fetched = [];
            SafeUrlFetcher::fake(static function (string $url) use (&$fetched): string {
                $fetched[] = $url;

                return '%PDF-1.4 fake bytes';
            });
            Http::fake([
                'slack.com/api/users.lookupByEmail' => Http::response(['ok' => true, 'user' => ['id' => 'U123']]),
                'slack.com/api/conversations.open' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']]),
                'slack.com/api/files.getUploadURLExternal' => Http::response([
                    'ok' => true,
                    'upload_url' => 'https://files.slack.com/upload/v1/abc123',
                    'file_id' => 'F123',
                ]),
                'files.slack.com/upload/v1/abc123' => Http::response('', 200),
                'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true]),
                'slack.com/api/chat.postMessage' => Http::response(['ok' => true, 'ts' => '1700000000.000100']),
            ]);

            $result = new ResendBillAttachmentTool()
                ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
                ->__invoke(bill_id: $bill->getId());

            $this->assertTrue($result['resent'], 'The legacy custom-field attachment must still be resolvable.');
            $this->assertContains('https://cdn.example.test/legacy.pdf', $fetched);
        } finally {
            $this->kanvasApp->set(ApprovalConfigurationEnum::SLACK_NOTIFIER_AGENT_ID->value, $originalNotifierAgentId);
        }
    }

    /** A Filesystem attachment is the current shape and must win over any stale legacy custom field. */
    public function test_a_filesystem_attachment_wins_over_a_stale_legacy_custom_field(): void
    {
        $bill = $this->receivedBill('Precedence Vendor');
        $bill->set(ApprovalCustomFieldEnum::SOURCE_ATTACHMENT_URL->value, 'https://cdn.example.test/stale-legacy.pdf');
        $bill->set(ApprovalCustomFieldEnum::SOURCE_ATTACHMENT_FILENAME->value, 'stale-legacy.pdf');

        $current = $this->createFilesystemRow(
            url: 'https://cdn.example.test/current-invoice.pdf',
            name: 'current-invoice.pdf',
        );

        new AttachBillFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: $bill->getId(), filesystem_id: $current->getId());

        $stored = $bill->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value);
        $this->assertNotNull($stored);
        $this->assertSame('https://cdn.example.test/current-invoice.pdf', $stored->filesystem->url);
    }

    public function test_resend_bill_attachment_resends_the_stored_pdf(): void
    {
        $vendor = $this->seedTestOrganization('Windwalk Games Corp');
        new AddApproverToOrganizationAction($vendor, static::$cachedUser)->execute();
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['name' => 'Apex', 'user_id' => static::$cachedUser->getId()]);
        $agent->set(AgentChannelTokenEnum::SLACK_BOT_TOKEN->value, 'xoxb-test-token');
        $originalNotifierAgentId = $this->kanvasApp->get(ApprovalConfigurationEnum::SLACK_NOTIFIER_AGENT_ID->value);
        $this->kanvasApp->set(ApprovalConfigurationEnum::SLACK_NOTIFIER_AGENT_ID->value, (string) $agent->getId());

        try {
            SafeUrlFetcher::fake(static fn (string $url): string => '%PDF-1.4 fake bytes');
            Http::fake([
                'slack.com/api/users.lookupByEmail' => Http::response(['ok' => true, 'user' => ['id' => 'U123']]),
                'slack.com/api/conversations.open' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']]),
                'slack.com/api/files.getUploadURLExternal' => Http::response([
                    'ok' => true,
                    'upload_url' => 'https://files.slack.com/upload/v1/abc123',
                    'file_id' => 'F123',
                ]),
                'files.slack.com/upload/v1/abc123' => Http::response('', 200),
                'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true]),
                'slack.com/api/chat.postMessage' => Http::response(['ok' => true, 'ts' => '1700000000.000100']),
            ]);

            $pdf = $this->createFilesystemRow(
                url: 'https://cdn.example.test/invoice-resend.pdf',
                name: 'invoice-resend.pdf',
            );

            $created = new CreateApBillTool()
                ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
                ->__invoke(
                    vendor_name: 'Windwalk Games Corp',
                    amount: 500.0,
                    gl_account_number: $accountCode,
                    memo: 'Resend test',
                    invoice_number: 'RESEND-1',
                    approve_immediately: false,
                    source_email_message_id: 'MSG_RESEND_1',
                    source_attachment_filesystem_id: $pdf->getId(),
                );

            $result = new ResendBillAttachmentTool()
                ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
                ->__invoke(bill_id: (int) $created['bill_id']);

            $this->assertTrue($result['resent']);
            Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'files.getUploadURLExternal'));
        } finally {
            $this->kanvasApp->set(ApprovalConfigurationEnum::SLACK_NOTIFIER_AGENT_ID->value, $originalNotifierAgentId);
        }
    }

    public function test_resend_bill_attachment_reports_no_attachment_on_file(): void
    {
        $vendor = $this->seedTestOrganization('Windwalk Games Corp');
        new AddApproverToOrganizationAction($vendor, static::$cachedUser)->execute();
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'No attachment on file',
                invoice_number: 'RESEND-2',
                approve_immediately: false,
            );

        $result = new ResendBillAttachmentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: (int) $created['bill_id']);

        $this->assertFalse($result['resent']);
        $this->assertSame('no_attachment_on_file', $result['reason']);
    }

    public function test_resend_bill_attachment_reports_bill_not_found(): void
    {
        $result = new ResendBillAttachmentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(bill_id: 999999999);

        $this->assertFalse($result['resent']);
        $this->assertSame('bill_not_found', $result['reason']);
    }

    public function test_approve_pending_item_requires_the_configured_approver(): void
    {
        $vendor = $this->seedTestOrganization('Windwalk Games Corp');
        $vendor->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, 'someone-else-' . uniqid() . '@example.test');

        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Approval flow test',
                invoice_number: 'APR-1',
                approve_immediately: false,
            );

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'bill', target_id: (int) $created['bill_id']);

        $this->assertFalse($result['approved']);
        $this->assertSame('not_authorized', $result['reason']);
    }

    public function test_approve_pending_item_reports_no_approver_configured_when_the_vendor_has_none(): void
    {
        $this->seedTestOrganization('Windwalk Games Corp');
        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Approval flow test',
                invoice_number: 'APR-1B',
                approve_immediately: false,
            );

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'bill', target_id: (int) $created['bill_id']);

        $this->assertFalse($result['approved']);
        $this->assertSame('no_approver_configured', $result['reason']);
    }

    public function test_approve_pending_item_approves_a_pending_bill_and_carries_the_source_email(): void
    {
        $vendor = $this->seedTestOrganization('Windwalk Games Corp');
        $vendor->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $pdf = $this->createFilesystemRow(
            url: 'https://cdn.example.test/invoice-apr-2.pdf',
            name: 'invoice-apr-2.pdf',
        );

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Approval flow test',
                invoice_number: 'APR-2',
                approve_immediately: false,
                source_email_message_id: 'MSG_APR_2',
                source_attachment_filesystem_id: $pdf->getId(),
            );

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'bill', target_id: (int) $created['bill_id']);

        $this->assertTrue($result['approved']);
        $this->assertSame('MSG_APR_2', $result['source_email_message_id']);
        $this->assertSame('https://cdn.example.test/invoice-apr-2.pdf', $result['source_attachment_url']);
        $this->assertSame('invoice-apr-2.pdf', $result['source_attachment_filename']);
        $this->assertSame(static::$cachedUser->email, $result['approved_by']);
        $this->assertNotEmpty($result['approved_at']);

        $bill = Bill::query()->where('id', $created['bill_id'])->first();
        $this->assertSame(BillDocumentStatusEnum::RECEIVED, $bill->document_status);
    }

    public function test_add_organization_approver_links_an_existing_kanvas_user(): void
    {
        $vendor = $this->seedTestOrganization('Add Approver Existing User Corp');
        $existingUser = Users::factory()->create(['email' => 'existing-tool-approver-' . uniqid() . '@example.test']);

        $result = new AddOrganizationApproverTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(organization_id: $vendor->getId(), approver_email: $existingUser->email);

        $this->assertTrue($result['linked']);
        $this->assertSame([$existingUser->email], $result['approvers']);
    }

    public function test_add_organization_approver_creates_a_minimal_user_when_none_matches(): void
    {
        $vendor = $this->seedTestOrganization('Add Approver New User Corp');
        $newEmail = 'brand-new-tool-approver-' . uniqid() . '@example.test';

        $result = new AddOrganizationApproverTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(organization_id: $vendor->getId(), approver_email: $newEmail);

        $this->assertTrue($result['linked']);
        $this->assertSame([$newEmail], $result['approvers']);
    }

    public function test_add_organization_approver_rejects_an_invalid_email(): void
    {
        $vendor = $this->seedTestOrganization('Add Approver Invalid Email Corp');

        $result = new AddOrganizationApproverTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(organization_id: $vendor->getId(), approver_email: 'not-an-email');

        $this->assertFalse($result['linked']);
        $this->assertSame('invalid_email', $result['reason']);
    }

    public function test_add_organization_approver_reports_not_found_for_an_unknown_organization(): void
    {
        $result = new AddOrganizationApproverTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(organization_id: 999999999, approver_email: 'someone@example.test');

        $this->assertFalse($result['linked']);
        $this->assertSame('organization_not_found', $result['reason']);
    }

    public function test_organization_approvers_take_priority_over_the_legacy_field_and_any_one_may_approve(): void
    {
        $vendor = $this->seedTestOrganization('Multi Approver Vendor Corp');
        $vendor->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, 'not-a-real-approver-' . uniqid() . '@example.test');

        $approverOne = Users::factory()->create(['email' => 'approver-one-' . uniqid() . '@example.test']);
        $approverTwo = Users::factory()->create(['email' => 'approver-two-' . uniqid() . '@example.test']);
        new AddApproverToOrganizationAction($vendor, $approverOne)->execute();
        new AddApproverToOrganizationAction($vendor, $approverTwo)->execute();

        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Multi Approver Vendor Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Multi approver test',
                invoice_number: 'MULTI-1',
                approve_immediately: false,
            );

        $this->assertSame('', $created['approved_by_flag']);

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, $approverTwo)
            ->__invoke(target_type: 'bill', target_id: (int) $created['bill_id']);

        $this->assertTrue($result['approved']);
        $this->assertSame($approverTwo->email, $result['approved_by']);
    }

    public function test_approve_pending_item_reports_not_found_when_nothing_pending(): void
    {
        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'bill', target_id: 999999999);

        $this->assertFalse($result['approved']);
        $this->assertSame('not_found', $result['reason']);
    }

    public function test_approve_pending_item_authorizes_the_conversation_human_not_the_agents_own_identity(): void
    {
        $vendor = $this->seedTestOrganization('Windwalk Games Corp');
        $vendor->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $accountCode = $this->accountCode(AccountSubTypeEnum::TRAVEL_AND_MEALS);

        $created = new CreateApBillTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                vendor_name: 'Windwalk Games Corp',
                amount: 500.0,
                gl_account_number: $accountCode,
                memo: 'Approval flow test',
                invoice_number: 'APR-3',
                approve_immediately: false,
            );

        // Mirrors an @mention/channel turn: setConfiguration() receives the agent's OWN user, distinct
        // from the human actually approving, exactly like SlackUserResolverService resolving a DM sender.
        $agentOwnUser = Users::factory()->create(['email' => 'agent-own-user-' . uniqid() . '@internal.test']);
        $agentType = AgentType::factory()->withAppId($this->kanvasApp->getId())->create(['provider' => 'neuron']);
        $agentModel = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['agent_type_id' => $agentType->getId(), 'user_id' => $agentOwnUser->getId()]);

        $handler = new AccountsPayableAgent();
        $handler->setConfiguration($agentModel, user: $agentOwnUser);
        $handler->setConversationHuman(static::$cachedUser);

        $approveTool = null;
        foreach ($handler->getTools() as $tool) {
            if ($tool instanceof ApprovePendingItemTool) {
                $approveTool = $tool;

                break;
            }
        }

        $this->assertNotNull($approveTool, 'approve_pending_item must be registered once the conversation human is known.');

        $result = $approveTool->__invoke(target_type: 'bill', target_id: (int) $created['bill_id']);

        $this->assertTrue($result['approved'], 'The configured approver must be authorized even when the agent turn is wired with its own identity.');
        $this->assertSame(static::$cachedUser->email, $result['approved_by']);
    }

    public function test_money_tools_load_only_when_a_real_person_is_asking(): void
    {
        // An inbound-email or scheduled turn runs as the agent's own user with no conversation human, so
        // requestingHuman() falls back to that user: a vendor's email must not reach these tools.
        $agentOwnUser = Users::factory()->create(['email' => 'agent-own-user-' . uniqid() . '@internal.test']);
        $agentType = AgentType::factory()->withAppId($this->kanvasApp->getId())->create(['provider' => 'neuron']);
        $agentModel = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['agent_type_id' => $agentType->getId(), 'user_id' => $agentOwnUser->getId()]);

        $gated = [
            'record_bill_payment',
            'ingest_bank_statement',
            'respond_to_vendor_ecf',
            'settle_from_suspense',
            'update_ap_bill',
            'submit_ap_bill_for_approval',
        ];
        $toolNames = static fn (AccountsPayableAgent $handler): array => array_map(
            static fn ($tool): string => $tool->getName(),
            $handler->getTools()
        );

        $emailTurn = new AccountsPayableAgent();
        $emailTurn->setConfiguration($agentModel, user: $agentOwnUser);

        $this->assertSame([], array_values(array_intersect($gated, $toolNames($emailTurn))));

        $personTurn = new AccountsPayableAgent();
        $personTurn->setConfiguration($agentModel, user: $agentOwnUser);
        $personTurn->setConversationHuman(static::$cachedUser);

        $this->assertSame($gated, array_values(array_intersect($gated, $toolNames($personTurn))));
    }

    public function test_find_vendor_returns_a_dead_end_message_when_nothing_matches(): void
    {
        // A bare count=0 reads as "try again" to the model, which is how the same name got re-queried
        // until the run budget tripped (Sentry KANVAS-ECOSYSTEM-64Q).
        $result = new FindVendorTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(name: 'Nonexistent Vendor ' . uniqid());

        $this->assertSame(0, (int) $result['count']);
        $this->assertArrayHasKey('message', $result);
        $this->assertStringContainsString('Retrying the same name will not help', $result['message']);
    }

    /**
     * AP staff drive these per-record tools once per row over an invoice batch/remittance, so each must key
     * its run budget by inputs — otherwise the 11th DISTINCT call in a turn trips NeuronAI's per-tool-name
     * cap and aborts the whole turn (Sentry KANVAS-ECOSYSTEM-64Q).
     */
    public function test_ap_per_record_tools_key_their_run_budget_by_inputs(): void
    {
        $tools = [
            new FindVendorTool(),
            new FindBillTool(),
            new FindPurchaseOrderTool(),
            new MatchBillsForPaymentTool(),
            new CreateApBillTool(),
            new ApplyApPaymentTool(),
        ];

        foreach ($tools as $tool) {
            $this->assertRunKeyFollowsInputs($tool);
        }
    }

    public function test_apply_ap_payment_posts_an_identical_repeat_once_per_turn(): void
    {
        $bill = $this->receivedBill('Repeat Payment Vendor');
        $tool = new ApplyApPaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $first = $tool->__invoke(bill_id: $bill->getId(), amount: 100.0, reference: 'WIRE-REPEAT');
        $second = $tool->__invoke(bill_id: $bill->getId(), amount: 100.0, reference: 'WIRE-REPEAT');

        $this->assertTrue($first['applied']);
        $this->assertTrue($second['repeat_call']);
        $this->assertSame(ToolOutcomeEnum::NOOP->value, $second['outcome']);
        $this->assertSame($first['payment_id'], $second['payment_id']);
        $this->assertSame(200.0, (float) $bill->fresh()->balance_due_native);
    }

    public function test_import_vendor_approvers_reports_file_not_found_for_unknown_filesystem_id(): void
    {
        $result = new ImportVendorApproversTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(filesystem_id: 999999999);

        $this->assertFalse($result['imported']);
        $this->assertSame('file_not_found', $result['reason']);
    }

    public function test_import_vendor_approvers_reports_file_not_found_for_a_cross_tenant_file(): void
    {
        $foreign = $this->createFilesystemRow(appsId: 999999998, extension: 'xlsx', fileType: 'xlsx');

        $result = new ImportVendorApproversTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(filesystem_id: $foreign->getId());

        $this->assertFalse($result['imported']);
        $this->assertSame('file_not_found', $result['reason']);
    }

    public function test_import_vendor_approvers_reports_file_not_found_for_a_cross_company_file(): void
    {
        $foreign = $this->createFilesystemRow(companiesId: 999999997, extension: 'xlsx', fileType: 'xlsx');

        $result = new ImportVendorApproversTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(filesystem_id: $foreign->getId());

        $this->assertFalse($result['imported']);
        $this->assertSame('file_not_found', $result['reason']);
    }

    public function test_import_vendor_approvers_reports_file_not_found_for_a_soft_deleted_file(): void
    {
        $deleted = $this->createFilesystemRow(extension: 'xlsx', fileType: 'xlsx');
        $deleted->is_deleted = true;
        $deleted->save();

        $result = new ImportVendorApproversTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(filesystem_id: $deleted->getId());

        $this->assertFalse($result['imported']);
        $this->assertSame('file_not_found', $result['reason']);
    }

    public function test_import_vendor_approvers_from_rows_links_and_creates_and_reports_skips(): void
    {
        $vendor = $this->seedTestOrganization('Import Rows Match Test Corp');
        $newVendorName = 'Import Rows Brand New Vendor ' . uniqid();

        $rows = [
            ['Vendor Name', 'Approver Name', 'Approver Email'],
            ['Import Rows Match Test Corp', 'Someone', 'match-approver@example.test'],
            [$newVendorName, 'Someone Else', 'new-vendor-approver@example.test'],
            ['No Email Vendor ' . uniqid(), 'Inventory supplier', ''],
        ];

        $result = new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, $rows)->execute();

        $this->assertSame(1, $result['updated']);
        $this->assertSame(1, $result['created']);
        $this->assertCount(1, $result['no_email']);
        $this->assertSame([], $result['ambiguous']);
        $this->assertCount(2, $result['linked'], 'Both the matched and the newly-created vendor must appear in the audit trail.');

        $vendor->refresh();
        $this->assertSame('match-approver@example.test', $vendor->get(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value));

        $created = Organization::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->where('name', $newVendorName)
            ->first();
        $this->assertNotNull($created);
        $this->assertSame('new-vendor-approver@example.test', $created->get(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value));
    }

    public function test_import_vendor_approvers_skips_a_junk_email_cell_without_creating_anything(): void
    {
        $vendorName = 'Import Rows Junk Email Vendor ' . uniqid();

        $rows = [
            ['Vendor Name', 'Approver Name', 'Approver Email'],
            [$vendorName, 'Someone', 'TBD'],
        ];

        $result = new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, $rows)->execute();

        $this->assertSame(0, $result['updated']);
        $this->assertSame(0, $result['created']);
        $this->assertCount(1, $result['invalid_email']);
        $this->assertNull(
            Organization::query()
                ->where('apps_id', $this->kanvasApp->getId())
                ->where('companies_id', $this->company->getId())
                ->where('name', $vendorName)
                ->first()
        );
        $this->assertNull(Users::query()->where('email', 'TBD')->first());
    }

    public function test_import_vendor_approvers_links_a_single_weak_candidate_and_is_idempotent_on_rerun(): void
    {
        $tok = uniqid();
        $candidate = $this->seedTestOrganization("Acme Imports Group Holdings {$tok}");

        $rows = [
            ['Vendor Name', 'Approver Name', 'Approver Email'],
            ["Acme {$tok}", 'Someone', 'single-candidate-approver@example.test'],
        ];

        $first = new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, $rows)->execute();

        $this->assertSame(1, $first['updated']);
        $this->assertSame(0, $first['created']);
        $this->assertSame(0, $first['unchanged']);
        $this->assertSame([], $first['ambiguous']);
        $this->assertSame([], $first['linked'], 'A low-confidence link must not be reported as a routine success.');
        $this->assertCount(1, $first['linked_low_confidence']);
        $this->assertStringContainsString($candidate->name, $first['linked_low_confidence'][0]);

        $candidate->refresh();
        $this->assertSame('single-candidate-approver@example.test', $candidate->get(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value));

        // Re-running with the exact same row must not touch it again — only report it unchanged.
        $second = new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, $rows)->execute();

        $this->assertSame(0, $second['updated']);
        $this->assertSame(0, $second['created']);
        $this->assertSame(1, $second['unchanged']);
    }

    public function test_import_vendor_approvers_treats_an_email_case_difference_as_unchanged(): void
    {
        $vendor = $this->seedTestOrganization('Case Insensitive Test Corp ' . uniqid());

        new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, [
            ['Vendor Name', 'Approver Name', 'Approver Email'],
            [$vendor->name, 'Someone', 'Case.Approver@Example.test'],
        ])->execute();

        $result = new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, [
            ['Vendor Name', 'Approver Name', 'Approver Email'],
            [$vendor->name, 'Someone', 'case.approver@example.test'],
        ])->execute();

        $this->assertSame(0, $result['updated']);
        $this->assertSame(1, $result['unchanged']);
    }

    public function test_import_vendor_approvers_still_treats_a_real_tie_between_candidates_as_ambiguous(): void
    {
        $tok = uniqid();
        $this->seedTestOrganization("Blended North Group {$tok}");
        $this->seedTestOrganization("Blended South Group {$tok}");

        $rows = [
            ['Vendor Name', 'Approver Name', 'Approver Email'],
            ["Blended Group {$tok}", 'Someone', 'ambiguous-approver@example.test'],
        ];

        $result = new ImportVendorApproversFromRowsAction($this->kanvasApp, $this->company, $rows)->execute();

        $this->assertSame(0, $result['updated']);
        $this->assertSame(0, $result['created']);
        $this->assertSame([], $result['linked_low_confidence']);
        $this->assertCount(1, $result['ambiguous']);
    }
}
