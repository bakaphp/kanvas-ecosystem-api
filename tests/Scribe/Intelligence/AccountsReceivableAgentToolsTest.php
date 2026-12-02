<?php

declare(strict_types=1);

namespace Tests\Scribe\Intelligence;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Acumatica\Enums\CustomFieldEnum;
use Kanvas\Intelligence\AgentRuntime\Enums\AgentChannelTokenEnum;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\Accounting\AccountsReceivableAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AddInvoiceNoteTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApplyArPaymentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApprovePendingItemTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\AttachInvoiceFileTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\CreateArCreditMemoTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\CreateArInvoiceTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindCustomerTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindInvoiceTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ListOverdueInvoicesTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\MatchInvoicesForPaymentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ResendInvoiceAttachmentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\VoidArInvoiceTool;
use Kanvas\Scribe\Approvals\Enums\ApprovalAttachmentFieldEnum;
use Kanvas\Scribe\Approvals\Enums\OrganizationApproverCustomFieldEnum;
use Kanvas\Scribe\Invoices\Enums\ConfigurationEnum as InvoiceConfigurationEnum;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Models\InvoiceLine;
use Kanvas\Scribe\Invoices\Models\InvoicePaymentAllocation;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\Ledger\Models\JournalEntry;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Users\Models\Users;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\AssertsToolRunKeys;

class AccountsReceivableAgentToolsTest extends ScribeTestCase
{
    use AssertsToolRunKeys;

    public function test_find_customer_tool_returns_native_organization_candidates(): void
    {
        $customer = $this->seedTestOrganization('Acme Corporation');

        $result = new FindCustomerTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(name: 'Acme Corp');

        $this->assertGreaterThanOrEqual(1, (int) $result['count']);
        $this->assertSame($customer->getId(), $result['customers'][0]['organization_id']);
        $this->assertArrayNotHasKey('acumatica_customer_code', $result['customers'][0]);
    }

    public function test_find_invoice_returns_full_detail_or_not_found(): void
    {
        $invoice = Invoice::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'document_type' => 'invoice',
            'invoice_number' => 'INV-5150',
            'billable_display_name' => 'Acme Corporation',
            'document_status' => InvoiceDocumentStatusEnum::ISSUED->value,
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'subtotal_native' => 1250.0,
            'total_native' => 1250.0,
            'paid_native' => 250.0,
            'balance_due_native' => 1000.0,
            'subtotal_base' => 1250.0,
            'total_base' => 1250.0,
            'paid_base' => 250.0,
            'balance_due_base' => 1000.0,
            'issued_date' => Carbon::parse('2026-06-01'),
            'due_date' => Carbon::parse('2026-07-01'),
            'source' => 'acumatica',
        ]);
        InvoiceLine::create([
            'invoice_id' => $invoice->id,
            'sort_order' => 1,
            'sku' => 'RL-KP336',
            'description' => 'Kraken Elite 360',
            'quantity' => 5,
            'unit_price_native' => 250.0,
        ]);

        $found = new FindInvoiceTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(invoice_number: 'INV-5150');
        $this->assertTrue($found['found']);
        $this->assertSame('Acme Corporation', $found['customer']);
        $this->assertSame(1000.0, (float) $found['balance_due_native']);
        $this->assertCount(1, $found['lines']);
        $this->assertSame('RL-KP336', $found['lines'][0]['sku']);

        $missing = new FindInvoiceTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser)->__invoke(invoice_number: 'DOES-NOT-EXIST');
        $this->assertFalse($missing['found']);
    }

    /**
     * A draft has no number until it is issued, and an agent asked "are you sure you created 24084?" looked it up
     * by number, got found=false, and told the person the invoice did not exist.
     */
    public function test_find_invoice_finds_a_numberless_draft_by_its_id(): void
    {
        $draft = Invoice::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'document_type' => 'invoice',
            'invoice_number' => null,
            'quote_id' => 3801,
            'billable_display_name' => 'Cresa Santo Domingo',
            'document_status' => InvoiceDocumentStatusEnum::DRAFT->value,
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'subtotal_native' => 5000.0,
            'total_native' => 5900.0,
            'balance_due_native' => 5900.0,
            'subtotal_base' => 5000.0,
            'total_base' => 5900.0,
            'balance_due_base' => 5900.0,
            'issued_date' => Carbon::parse('2026-11-09'),
            'due_date' => Carbon::parse('2026-11-09'),
            'source' => 'kanvas',
        ]);
        $tool = new FindInvoiceTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $byId = $tool->__invoke(invoice_id: $draft->getId());
        $this->assertTrue($byId['found']);
        $this->assertSame('draft', $byId['document_status']);
        $this->assertSame(3801, $byId['quote_id']);
        $this->assertNull($byId['invoice_number']);

        $typedAsNumber = $tool->__invoke(invoice_number: (string) $draft->getId());
        $this->assertTrue($typedAsNumber['found'], 'a person typing the id they see still finds it');

        $this->assertFalse($tool->__invoke()['found'], 'nothing to look up');
    }

    public function test_find_invoice_names_the_customer_of_a_draft_that_has_no_name_snapshot_yet(): void
    {
        $customer = $this->seedTestOrganization('Draft Customer Inc');
        $draft = Invoice::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'customer_organization_id' => $customer->getId(),
            'document_type' => 'invoice',
            'document_status' => InvoiceDocumentStatusEnum::DRAFT->value,
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'subtotal_native' => 100.0,
            'total_native' => 100.0,
            'balance_due_native' => 100.0,
            'subtotal_base' => 100.0,
            'total_base' => 100.0,
            'balance_due_base' => 100.0,
            'issued_date' => Carbon::parse('2026-11-09'),
            'due_date' => Carbon::parse('2026-11-09'),
            'source' => 'kanvas',
        ]);

        $found = new FindInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $draft->getId());

        $this->assertSame('Draft Customer Inc', $found['customer']);
    }

    public function test_list_overdue_invoices_filters_by_customer(): void
    {
        $target = $this->seedTestOrganization('Overdue Target Inc');
        $other = $this->seedTestOrganization('Someone Else Inc');

        $overdueForTarget = Invoice::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'document_type' => DocumentTypeEnum::INVOICE,
            'invoice_number' => 'INV-OVERDUE-TARGET',
            'customer_organization_id' => $target->getId(),
            'billable_display_name' => 'Overdue Target Inc',
            'document_status' => InvoiceDocumentStatusEnum::ISSUED->value,
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'subtotal_native' => 500.0, 'total_native' => 500.0, 'paid_native' => 0.0, 'balance_due_native' => 500.0,
            'subtotal_base' => 500.0, 'total_base' => 500.0, 'paid_base' => 0.0, 'balance_due_base' => 500.0,
            'issued_date' => Carbon::today()->subDays(30),
            'due_date' => Carbon::today()->subDays(10),
            'source' => 'kanvas',
        ]);

        Invoice::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'document_type' => DocumentTypeEnum::INVOICE,
            'invoice_number' => 'INV-OVERDUE-OTHER',
            'customer_organization_id' => $other->getId(),
            'billable_display_name' => 'Someone Else Inc',
            'document_status' => InvoiceDocumentStatusEnum::ISSUED->value,
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'subtotal_native' => 700.0, 'total_native' => 700.0, 'paid_native' => 0.0, 'balance_due_native' => 700.0,
            'subtotal_base' => 700.0, 'total_base' => 700.0, 'paid_base' => 0.0, 'balance_due_base' => 700.0,
            'issued_date' => Carbon::today()->subDays(30),
            'due_date' => Carbon::today()->subDays(10),
            'source' => 'kanvas',
        ]);

        $result = new ListOverdueInvoicesTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer: 'Overdue Target');

        $numbers = array_column($result['invoices'], 'invoice_number');
        $this->assertContains('INV-OVERDUE-TARGET', $numbers);
        $this->assertNotContains('INV-OVERDUE-OTHER', $numbers);
        $this->assertSame($overdueForTarget->invoice_number, $numbers[0]);
    }

    public function test_apply_ar_payment_reports_not_found_for_unknown_invoice(): void
    {
        $result = new ApplyArPaymentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: 999999999, amount: 100.0, reference: 'CHK-1');

        $this->assertFalse($result['applied']);
        $this->assertSame('invoice_not_found', $result['reason']);
    }

    public function test_void_ar_invoice_reverses_it_in_the_kanvas_ledger(): void
    {
        $customer = $this->seedTestOrganization('Void AR Customer');
        $invoice = $this->issueTestInvoice($customer, 300.0);

        $result = new VoidArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $invoice->getId(), reason_code: 'requested_by_user');

        $this->assertTrue($result['voided']);
        $this->assertSame($invoice->getId(), $result['invoice_id']);
        $this->assertSame(InvoiceDocumentStatusEnum::VOIDED->value, $result['document_status']);
        $this->assertSame(InvoiceDocumentStatusEnum::VOIDED, $invoice->fresh()->document_status);
    }

    /** A wire recorded as a check (every payment was, the tool had no method) breaks the bank reconciliation. */
    public function test_apply_ar_payment_records_the_method_the_person_named(): void
    {
        $customer = $this->seedTestOrganization('Wire Payment Customer');
        $invoice = $this->issueTestInvoice($customer, 900.0);
        $tool = new ApplyArPaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $wire = $tool->__invoke(
            invoice_id: $invoice->getId(),
            amount: 300.0,
            reference: 'WIRE-31849382AA',
            method: 'bank transfer'
        );
        $this->assertTrue($wire['applied'], json_encode($wire));
        $this->assertSame(PaymentMethodEnum::WIRE->value, $wire['method']);
        $this->assertSame(PaymentMethodEnum::WIRE, Payment::query()->findOrFail($wire['payment_id'])->method);

        $card = $tool->__invoke(
            invoice_id: $invoice->getId(),
            amount: 300.0,
            reference: 'CARD-9',
            method: 'Tarjeta'
        );
        $this->assertSame(PaymentMethodEnum::CARD->value, $card['method']);

        $unnamed = $tool->__invoke(invoice_id: $invoice->getId(), amount: 100.0, reference: 'CHK-77');
        $this->assertSame(PaymentMethodEnum::CHECK->value, $unnamed['method'], 'no method named keeps the old default');

        $unknown = $tool->__invoke(
            invoice_id: $invoice->getId(),
            amount: 100.0,
            reference: 'X-1',
            method: 'crypto'
        );
        $this->assertFalse($unknown['applied']);
        $this->assertSame('invalid_method', $unknown['reason']);
        $this->assertStringContainsString('wire, ach, check, cash, card', $unknown['message']);
        $this->assertSame(200.0, (float) $invoice->fresh()->balance_due_native, 'the unknown method posted nothing');
    }

    public function test_apply_ar_payment_refuses_a_soft_deleted_invoice(): void
    {
        $customer = $this->seedTestOrganization('Deleted Invoice Customer');
        $invoice = $this->issueTestInvoice($customer, 200.0);
        Invoice::query()->whereKey($invoice->getId())->update(['is_deleted' => 1]);

        $result = new ApplyArPaymentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $invoice->getId(), amount: 200.0, reference: 'GONE-1');

        $this->assertFalse($result['applied']);
        $this->assertSame('invoice_not_found', $result['reason']);
    }

    public function test_apply_ar_payment_posts_an_identical_repeat_once_per_turn(): void
    {
        // Sentry KANVAS-ECOSYSTEM-6P5: ten payments posted in one turn, then the per-name budget killed it.
        $customer = $this->seedTestOrganization('Repeat Payment Customer');
        $invoice = $this->issueTestInvoice($customer, 300.0);
        $tool = new ApplyArPaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $first = $tool->__invoke(invoice_id: $invoice->getId(), amount: 100.0, reference: 'CHK-REPEAT');
        $second = $tool->__invoke(invoice_id: $invoice->getId(), amount: 100.0, reference: 'CHK-REPEAT');

        $this->assertTrue($first['applied']);
        $this->assertSame(ToolOutcomeEnum::OK->value, $first['outcome']);
        $this->assertTrue($second['repeat_call']);
        $this->assertSame(ToolOutcomeEnum::NOOP->value, $second['outcome']);
        $this->assertSame($first['payment_id'], $second['payment_id']);
        $this->assertStringContainsString('Nothing was posted now', $second['note']);
        $this->assertSame(200.0, (float) $invoice->fresh()->balance_due_native);
        $this->assertSame(1, InvoicePaymentAllocation::query()->where('invoice_id', $invoice->getId())->count());
    }

    public function test_apply_ar_payment_never_replays_a_miss_as_already_applied(): void
    {
        $tool = new ApplyArPaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $first = $tool->__invoke(invoice_id: 999999999, amount: 100.0, reference: 'CHK-MISS');
        $second = $tool->__invoke(invoice_id: 999999999, amount: 100.0, reference: 'CHK-MISS');

        $this->assertFalse($first['success']);
        $this->assertSame(ToolOutcomeEnum::NOT_FOUND->value, $second['outcome']);
        $this->assertArrayNotHasKey('repeat_call', $second);
    }

    public function test_apply_ar_payment_lets_a_different_payment_on_the_same_invoice_through(): void
    {
        $customer = $this->seedTestOrganization('Two Checks Customer');
        $invoice = $this->issueTestInvoice($customer, 300.0);
        $tool = new ApplyArPaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $tool->__invoke(invoice_id: $invoice->getId(), amount: 100.0, reference: 'CHK-A');
        $second = $tool->__invoke(invoice_id: $invoice->getId(), amount: 100.0, reference: 'CHK-B');

        $this->assertTrue($second['applied']);
        $this->assertArrayNotHasKey('repeat_call', $second);
        $this->assertSame(100.0, (float) $invoice->fresh()->balance_due_native);
    }

    public function test_apply_ar_payment_reads_a_refused_allocation_as_a_failure_and_keeps_it_retryable(): void
    {
        $customer = $this->seedTestOrganization('Overpay Customer');
        $invoice = $this->issueTestInvoice($customer, 300.0);
        $tool = new ApplyArPaymentTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $first = $tool->__invoke(invoice_id: $invoice->getId(), amount: 400.0, reference: 'CHK-OVER');
        $second = $tool->__invoke(invoice_id: $invoice->getId(), amount: 400.0, reference: 'CHK-OVER');

        $this->assertFalse($first['applied']);
        $this->assertFalse($first['success']);
        $this->assertSame('allocation_failed', $first['reason']);
        $this->assertSame(ToolOutcomeEnum::INVALID_ARGS->value, $first['outcome']);
        $this->assertArrayNotHasKey('repeat_call', $second);
        $this->assertSame(300.0, (float) $invoice->fresh()->balance_due_native);
    }

    public function test_apply_ar_payment_allocates_natively_without_an_external_invoice_reference(): void
    {
        $customer = $this->seedTestOrganization('Native Payment Customer');
        $invoice = $this->issueTestInvoice($customer, 300.0);

        $result = new ApplyArPaymentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $invoice->getId(), amount: 100.0, reference: 'NATIVE-CHK-1');

        $this->assertTrue($result['applied']);
        $this->assertSame($invoice->getId(), $result['invoice_id']);
        $this->assertNotEmpty($result['payment_id']);
        $this->assertSame(100.0, $result['amount']);
        $this->assertSame('NATIVE-CHK-1', $result['payment_ref']);
        $this->assertSame(200.0, (float) $result['remaining_balance']);
        $this->assertSame(200.0, (float) $invoice->fresh()->balance_due_native);
    }

    public function test_create_ar_invoice_refuses_an_empty_customer_name(): void
    {
        $result = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer_name: '', amount: 50.0, memo: 'test invoice');

        $this->assertFalse($result['created']);
        $this->assertSame('customer_name_required', $result['reason']);
    }

    public function test_create_ar_invoice_leaves_it_open_with_no_auto_payment(): void
    {
        $customer = $this->seedTestOrganization('Open Invoice Customer');
        $customer->set(CustomFieldEnum::CUSTOMER_ID->value, 'C0000999');

        $result = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer_name: 'Open Invoice Customer', amount: 50.0, memo: 'test invoice');

        $this->assertTrue($result['created']);
        $this->assertArrayNotHasKey('payment_id', $result);
        $this->assertArrayNotHasKey('payment_ref', $result);

        $allocations = InvoicePaymentAllocation::query()
            ->where('invoice_id', $result['invoice_id'])
            ->count();
        $this->assertSame(0, $allocations);
    }

    public function test_create_ar_invoice_treats_an_explicit_null_issue_immediately_flag_as_the_default(): void
    {
        // The LLM may send null for an omitted optional boolean, so normalize it before branching.
        $customer = $this->seedTestOrganization('Null Flag Customer');
        $customer->set(CustomFieldEnum::CUSTOMER_ID->value, 'C0001001');

        $result = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Null Flag Customer',
                amount: 275.0,
                memo: 'Null issue flag test',
                issue_immediately: null,
            );

        $this->assertTrue($result['created']);
        $this->assertSame('draft', $result['document_status'], 'The default is submit for approval, never issue.');
    }

    public function test_create_ar_invoice_with_issue_immediately_false_submits_draft_for_approval(): void
    {
        $customer = $this->seedTestOrganization('Pending Invoice Customer');
        $customer->set(CustomFieldEnum::CUSTOMER_ID->value, 'C0001000');

        $result = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Pending Invoice Customer',
                amount: 275.0,
                memo: 'Pending flow test',
                issue_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertSame('draft', $result['document_status']);
        $this->assertSame(275.0, (float) $result['remaining_balance']);
        $this->assertArrayNotHasKey('invoice_ref', $result);
        $this->assertSame('NOT IN APPROVER LIST', $result['approved_by_flag']);

        $invoice = Invoice::query()->where('id', $result['invoice_id'])->first();
        $this->assertSame(InvoiceDocumentStatusEnum::DRAFT, $invoice->document_status);
    }

    public function test_create_ar_invoice_leaves_the_approved_by_flag_blank_when_an_approver_is_configured(): void
    {
        $customer = $this->seedTestOrganization('Flagged Invoice Customer');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, 'approver-' . uniqid() . '@example.test');

        $result = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Flagged Invoice Customer',
                amount: 275.0,
                memo: 'Has approver test',
                issue_immediately: false,
            );

        $this->assertTrue($result['created']);
        $this->assertSame('', $result['approved_by_flag']);
    }

    public function test_approve_pending_item_requires_the_configured_approver(): void
    {
        $customer = $this->seedTestOrganization('Approval Flow Customer');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, 'someone-else-' . uniqid() . '@example.test');

        $created = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Approval Flow Customer',
                amount: 300.0,
                memo: 'Approval flow test',
                issue_immediately: false,
            );

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'invoice', target_id: (int) $created['invoice_id']);

        $this->assertFalse($result['approved']);
        $this->assertSame('not_authorized', $result['reason']);
    }

    public function test_approve_pending_item_reports_no_approver_configured_when_the_customer_has_none(): void
    {
        $this->seedTestOrganization('Approval Flow Customer 1B');

        $created = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Approval Flow Customer 1B',
                amount: 300.0,
                memo: 'Approval flow test',
                issue_immediately: false,
            );

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'invoice', target_id: (int) $created['invoice_id']);

        $this->assertFalse($result['approved']);
        $this->assertSame('no_approver_configured', $result['reason']);
    }

    public function test_approve_pending_item_approves_a_pending_invoice_and_carries_the_source_email(): void
    {
        $customer = $this->seedTestOrganization('Approval Flow Customer 2');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $pdf = $this->createFilesystemRow(
            url: 'https://cdn.example.test/invoice-ar-apr-1.pdf',
            name: 'invoice-ar-apr-1.pdf',
        );

        $created = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Approval Flow Customer 2',
                amount: 300.0,
                memo: 'Approval flow test',
                issue_immediately: false,
                source_email_message_id: 'MSG_AR_APR_1',
                source_attachment_filesystem_id: $pdf->getId(),
            );

        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'invoice', target_id: (int) $created['invoice_id']);

        $this->assertTrue($result['approved']);
        $this->assertSame('MSG_AR_APR_1', $result['source_email_message_id']);
        $this->assertSame('https://cdn.example.test/invoice-ar-apr-1.pdf', $result['source_attachment_url']);
        $this->assertSame('invoice-ar-apr-1.pdf', $result['source_attachment_filename']);
        $this->assertSame(static::$cachedUser->email, $result['approved_by']);
        $this->assertNotEmpty($result['approved_at']);

        $invoice = Invoice::query()->where('id', $created['invoice_id'])->first();
        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->document_status);
    }

    public function test_approve_pending_item_reports_not_found_when_nothing_pending(): void
    {
        $result = new ApprovePendingItemTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(target_type: 'invoice', target_id: 999999999);

        $this->assertFalse($result['approved']);
        $this->assertSame('not_found', $result['reason']);
    }

    public function test_approve_pending_item_authorizes_the_conversation_human_not_the_agents_own_identity(): void
    {
        $customer = $this->seedTestOrganization('Approval Flow Customer 3');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $created = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Approval Flow Customer 3',
                amount: 300.0,
                memo: 'Approval flow test',
                issue_immediately: false,
            );

        // Mirrors an @mention/channel turn: setConfiguration() receives the agent's OWN user, distinct
        // from the human actually approving, exactly like SlackUserResolverService resolving a DM sender.
        $agentOwnUser = Users::factory()->create(['email' => 'agent-own-user-' . uniqid() . '@internal.test']);
        $agentType = AgentType::factory()->withAppId($this->kanvasApp->getId())->create(['provider' => 'neuron']);
        $agentModel = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['agent_type_id' => $agentType->getId(), 'user_id' => $agentOwnUser->getId()]);

        $handler = new AccountsReceivableAgent();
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

        $result = $approveTool->__invoke(target_type: 'invoice', target_id: (int) $created['invoice_id']);

        $this->assertTrue($result['approved'], 'The configured approver must be authorized even when the agent turn is wired with its own identity.');
        $this->assertSame(static::$cachedUser->email, $result['approved_by']);
    }

    public function test_match_invoices_for_payment_flags_the_exact_invoice(): void
    {
        $customer = $this->seedTestOrganization('Acme Corporation');

        Invoice::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'document_type' => 'invoice',
            'invoice_number' => 'INV-9001',
            'customer_organization_id' => $customer->getId(),
            'billable_display_name' => 'Acme Corporation',
            'document_status' => InvoiceDocumentStatusEnum::ISSUED->value,
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'subtotal_native' => 1200.0, 'total_native' => 1200.0, 'paid_native' => 0.0, 'balance_due_native' => 1200.0,
            'subtotal_base' => 1200.0, 'total_base' => 1200.0, 'paid_base' => 0.0, 'balance_due_base' => 1200.0,
            'issued_date' => Carbon::parse('2026-06-01'),
            'source' => 'kanvas',
        ]);

        $result = new MatchInvoicesForPaymentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer: 'Acme Corp', amount: 1200.0);

        $this->assertNotEmpty($result['open_invoices']);
        $this->assertSame('INV-9001', $result['exact_match']);
    }

    public function test_create_ar_credit_memo_requires_a_customer_name(): void
    {
        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer_name: '', invoice_number: 'REF-1', lines: [['control_account_number' => '71610', 'amount' => 50.0]]);

        $this->assertFalse($result['created']);
        $this->assertSame('customer_name_required', $result['reason']);
    }

    public function test_create_ar_credit_memo_requires_an_invoice_number(): void
    {
        $customer = $this->seedTestOrganization('Northwind');

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer_name: 'Northwind', invoice_number: '', lines: [['control_account_number' => '71610', 'amount' => 50.0]]);

        $this->assertFalse($result['created']);
        $this->assertSame('invoice_number_required', $result['reason']);
    }

    public function test_create_ar_credit_memo_reports_not_found_for_unknown_customer(): void
    {
        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer_name: 'Does Not Exist Inc', invoice_number: 'REF-1', lines: [['control_account_number' => '71610', 'amount' => 50.0]]);

        $this->assertFalse($result['created']);
        $this->assertSame('customer_not_found', $result['reason']);
    }

    public function test_create_ar_credit_memo_reports_not_found_for_unknown_control_account(): void
    {
        $this->seedTestOrganization('Northwind');

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(customer_name: 'Northwind', invoice_number: 'REF-1', lines: [['control_account_number' => 'DOES-NOT-EXIST', 'amount' => 50.0]]);

        $this->assertFalse($result['created']);
        $this->assertSame('account_not_found', $result['reason']);
    }

    public function test_create_ar_credit_memo_issues_a_standalone_credit_note(): void
    {
        $customer = $this->seedTestOrganization('Rebate QA Customer');
        $controlAccount = Account::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->where('account_sub_type', AccountSubTypeEnum::TRAVEL_AND_MEALS->value)
            ->firstOrFail();

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Rebate QA Customer',
                invoice_number: 'Spring Sell-Out Rebate (22/05-07/06)',
                lines: [
                    ['control_account_number' => $controlAccount->account_number, 'amount' => 250.0, 'description' => 'Promotion Discount'],
                ],
            );

        $this->assertTrue($result['created']);
        $this->assertSame('Rebate QA Customer', $result['customer']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $result['processed_at']);

        /** @var Invoice $creditNote */
        $creditNote = Invoice::query()->where('id', $result['credit_memo_id'])->firstOrFail();
        $this->assertSame(DocumentTypeEnum::CREDIT_NOTE, $creditNote->document_type);
        $this->assertNull($creditNote->parent_invoice_id);
        $this->assertSame('Spring Sell-Out Rebate (22/05-07/06)', $creditNote->invoice_number);
        $this->assertSame($customer->getId(), $creditNote->customer_organization_id);
        $this->assertSame(250.0, (float) $creditNote->total_native);

        $line = $creditNote->lines->first();
        $this->assertSame($controlAccount->getId(), $line->account_id);
    }

    public function test_create_ar_credit_memo_appends_optional_notes_from_the_request_email(): void
    {
        $this->seedTestOrganization('Notes QA Customer');
        $controlAccount = Account::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->where('account_sub_type', AccountSubTypeEnum::TRAVEL_AND_MEALS->value)
            ->firstOrFail();

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Notes QA Customer',
                invoice_number: 'Notes QA Reference',
                lines: [
                    ['control_account_number' => $controlAccount->account_number, 'amount' => 100.0],
                ],
                notes: 'Back-end rebate on sales-out, no VAT. Approved by the requester.',
            );

        $this->assertTrue($result['created']);

        /** @var Invoice $creditNote */
        $creditNote = Invoice::query()->where('id', $result['credit_memo_id'])->firstOrFail();
        $this->assertStringContainsString('Notes QA Reference', $creditNote->notes);
        $this->assertStringContainsString('Back-end rebate on sales-out, no VAT. Approved by the requester.', $creditNote->notes);
    }

    public function test_create_ar_credit_memo_without_an_account_debits_the_default_revenue_account(): void
    {
        $this->seedTestOrganization('Rebate Customer');

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Rebate Customer',
                invoice_number: 'Spring Rebate',
                lines: [['amount' => 120.0]],
            );

        $this->assertTrue($result['created']);

        $creditNote = Invoice::query()->where('id', $result['credit_memo_id'])->firstOrFail();
        $line = $creditNote->lines->first();
        $this->assertNull($line->account_id);
        $this->assertSame('Spring Rebate', $line->description);

        $debit = JournalEntry::query()
            ->where('source_type', 'credit_note')
            ->where('source_id', $creditNote->getId())
            ->firstOrFail()
            ->lines
            ->firstWhere('account_id', $this->accountIdBySubType(AccountSubTypeEnum::SERVICE_REVENUE));
        $this->assertSame(120.0, (float) $debit->debit_native);
    }

    public function test_create_ar_credit_memo_rejects_a_line_without_a_positive_amount(): void
    {
        $this->seedTestOrganization('Zero Line Customer');

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Zero Line Customer',
                invoice_number: 'Zero Line Reference',
                lines: [['description' => 'Rebate']],
            );

        $this->assertFalse($result['created']);
        $this->assertSame('invalid_line', $result['reason']);
    }

    public function test_create_ar_credit_memo_writes_natively_without_connector_notification(): void
    {
        Http::fake();
        $this->seedTestOrganization('Native Credit Memo Customer');
        $controlAccount = Account::query()
            ->where('apps_id', $this->kanvasApp->getId())
            ->where('companies_id', $this->company->getId())
            ->where('account_sub_type', AccountSubTypeEnum::TRAVEL_AND_MEALS->value)
            ->firstOrFail();

        $result = new CreateArCreditMemoTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'Native Credit Memo Customer',
                invoice_number: 'Native Credit Memo Reference',
                lines: [['control_account_number' => $controlAccount->account_number, 'amount' => 75.0]],
            );

        $this->assertTrue($result['created']);
        $this->assertTrue($result['issued']);
        Http::assertNothingSent();
    }

    public function test_add_invoice_note_reports_not_found_for_unknown_invoice(): void
    {
        $result = new AddInvoiceNoteTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: 999999999, note: 'Called customer.');

        $this->assertFalse($result['note_added']);
        $this->assertSame('invoice_not_found', $result['reason']);
    }

    public function test_resend_invoice_attachment_resends_the_stored_pdf(): void
    {
        $customer = $this->seedTestOrganization('Resend AR Customer');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['name' => 'Arc', 'user_id' => static::$cachedUser->getId()]);
        $agent->set(AgentChannelTokenEnum::SLACK_BOT_TOKEN->value, 'xoxb-test-token');
        // An invoice is sent by the AR notifier (falling back to AP's only when AR has none).
        $originalNotifierAgentId = $this->kanvasApp->get(InvoiceConfigurationEnum::AR_SLACK_NOTIFIER_AGENT_ID->value);
        $this->kanvasApp->set(InvoiceConfigurationEnum::AR_SLACK_NOTIFIER_AGENT_ID->value, (string) $agent->getId());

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
                url: 'https://cdn.example.test/invoice-ar-resend.pdf',
                name: 'invoice-ar-resend.pdf',
            );

            $created = new CreateArInvoiceTool()
                ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
                ->__invoke(
                    customer_name: 'Resend AR Customer',
                    amount: 400.0,
                    memo: 'AR resend test',
                    issue_immediately: false,
                    source_email_message_id: 'MSG_AR_RESEND_1',
                    source_attachment_filesystem_id: $pdf->getId(),
                );

            $this->assertArrayNotHasKey('attachment_warning', $created);

            $result = new ResendInvoiceAttachmentTool()
                ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
                ->__invoke(invoice_id: (int) $created['invoice_id']);

            $this->assertTrue($result['resent']);
            Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'files.getUploadURLExternal'));
        } finally {
            $this->kanvasApp->set(InvoiceConfigurationEnum::AR_SLACK_NOTIFIER_AGENT_ID->value, $originalNotifierAgentId);
        }
    }

    public function test_create_ar_invoice_warns_when_a_source_email_arrived_without_its_pdf(): void
    {
        $customer = $this->seedTestOrganization('AR Warning Customer');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $created = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'AR Warning Customer',
                amount: 250.0,
                memo: 'No PDF captured',
                issue_immediately: false,
                source_email_message_id: 'MSG_AR_NO_PDF',
            );

        $this->assertArrayHasKey('attachment_warning', $created);
    }

    public function test_resend_invoice_attachment_reports_when_there_is_nothing_on_file(): void
    {
        $customer = $this->seedTestOrganization('AR Nothing To Resend');
        $customer->set(OrganizationApproverCustomFieldEnum::APPROVER_EMAIL->value, static::$cachedUser->email);

        $created = new CreateArInvoiceTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(
                customer_name: 'AR Nothing To Resend',
                amount: 125.0,
                memo: 'No attachment',
                issue_immediately: false,
            );

        $result = new ResendInvoiceAttachmentTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: (int) $created['invoice_id']);

        $this->assertFalse($result['resent']);
        $this->assertSame('no_attachment_on_file', $result['reason']);
    }

    public function test_attach_invoice_file_accepts_a_filesystem_id_someone_handed_the_agent(): void
    {
        $invoice = $this->issuedInvoice('Attach AR Customer');
        $pdf = $this->createFilesystemRow(
            url: 'https://cdn.example.test/ar-handed-to-agent.pdf',
            name: 'ar-handed-to-agent.pdf',
        );

        $result = new AttachInvoiceFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $invoice->getId(), filesystem_id: $pdf->getId());

        $this->assertTrue($result['file_attached']);
        $this->assertSame('ar-handed-to-agent.pdf', $result['file_name']);

        $stored = $invoice->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value);
        $this->assertNotNull($stored);
        $this->assertSame($pdf->getId(), $stored->filesystem->getId());
    }

    public function test_attach_invoice_file_reports_an_unknown_filesystem_id_instead_of_attaching(): void
    {
        $invoice = $this->issuedInvoice('Attach AR Customer');

        $result = new AttachInvoiceFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $invoice->getId(), filesystem_id: 999999999);

        $this->assertFalse($result['file_attached']);
        $this->assertSame('file_not_found', $result['reason']);
        $this->assertNull($invoice->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value));
    }

    public function test_attach_invoice_file_requires_a_filesystem_id_or_a_url(): void
    {
        $invoice = $this->issuedInvoice('Attach AR Customer');

        $result = new AttachInvoiceFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: $invoice->getId());

        $this->assertFalse($result['file_attached']);
        $this->assertSame('no_file_given', $result['reason']);
    }

    /** AR mirror of the AP slot test: a PO must not silently replace the invoice PDF the approval flow reads. */
    public function test_attach_invoice_file_keeps_a_second_document_beside_the_source_invoice_pdf(): void
    {
        $invoice = $this->issuedInvoice('Attach AR Customer');
        $invoicePdf = $this->createFilesystemRow(url: 'https://cdn.example.test/ar-the-invoice.pdf', name: 'ar-the-invoice.pdf');
        $po = $this->createFilesystemRow(url: 'https://cdn.example.test/ar-po.pdf', name: 'ar-po.pdf');

        $tool = new AttachInvoiceFileTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $tool->__invoke(invoice_id: $invoice->getId(), filesystem_id: $invoicePdf->getId());
        $tool->__invoke(invoice_id: $invoice->getId(), filesystem_id: $po->getId(), field_name: 'po');

        $this->assertSame(
            $invoicePdf->getId(),
            $invoice->getFileByName(ApprovalAttachmentFieldEnum::INVOICE_PDF->value)->filesystem->getId(),
        );
        $this->assertSame($po->getId(), $invoice->getFileByName('po')->filesystem->getId());
    }

    private function issuedInvoice(string $customerName): Invoice
    {
        $customer = $this->seedTestOrganization($customerName);

        return $this->issueTestInvoice($customer, 400.0);
    }

    public function test_attach_invoice_file_reports_not_found_for_unknown_invoice(): void
    {
        $result = new AttachInvoiceFileTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(invoice_id: 999999999, file_url: 'https://example.test/credit.xlsx');

        $this->assertFalse($result['file_attached']);
        $this->assertSame('invoice_not_found', $result['reason']);
    }

    public function test_find_customer_returns_a_dead_end_message_when_nothing_matches(): void
    {
        // A bare count=0 reads as "try again" to the model, which is how the same name got re-queried
        // until the run budget tripped (Sentry KANVAS-ECOSYSTEM-64Q).
        $result = new FindCustomerTool()
            ->withContext($this->kanvasApp, $this->company, static::$cachedUser)
            ->__invoke(name: 'Nonexistent Customer ' . uniqid());

        $this->assertSame(0, (int) $result['count']);
        $this->assertSame(ToolOutcomeEnum::NOT_FOUND->value, $result['outcome']);
        $this->assertStringContainsString('Repeating this exact call will not find anything', $result['note']);
    }

    /**
     * AR staff drive these per-record tools once per row over a spreadsheet/remittance, so each must key
     * its run budget by inputs — otherwise the 11th DISTINCT call in a turn trips NeuronAI's per-tool-name
     * cap and aborts the whole turn (Sentry KANVAS-ECOSYSTEM-64Q, seen on find_customer mid-Excel).
     */
    public function test_ar_per_record_tools_key_their_run_budget_by_inputs(): void
    {
        $tools = [
            new FindCustomerTool(),
            new FindInvoiceTool(),
            new MatchInvoicesForPaymentTool(),
            new CreateArInvoiceTool(),
            new CreateArCreditMemoTool(),
            new ApplyArPaymentTool(),
        ];

        foreach ($tools as $tool) {
            $this->assertRunKeyFollowsInputs($tool);
        }
    }
}
