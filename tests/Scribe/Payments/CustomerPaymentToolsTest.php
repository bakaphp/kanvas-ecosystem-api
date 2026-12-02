<?php

declare(strict_types=1);

namespace Tests\Scribe\Payments;

use App\GraphQL\Scribe\Queries\Payments\CustomerCreditQuery;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApplyArPaymentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ApplyCustomerMoneyOnAccountTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\FindInvoiceTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ListCustomerMoneyOnAccountTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\RecordCustomerPrepaymentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\RefundCustomerMoneyOnAccountTool;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Actions\CreateScribePaymentAction;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;
use NeuronAI\Tools\Tool;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\Payments\Concerns\ResetsWriteOffLimit;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\AssertsToolRunKeys;

/**
 * The AR agent's side of what a customer payment can carry: withholdings, a write-off, money kept on account,
 * and that money applied or refunded later.
 */
#[Group('serial')]
final class CustomerPaymentToolsTest extends ScribeTestCase
{
    use AssertsToolRunKeys;
    use ResetsWriteOffLimit;

    public function test_a_payment_with_withholdings_and_a_bank_fee_closes_the_invoice(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Tool Withholding Customer'), 1000.0, 180.0);

        $result = $this->tool(ApplyArPaymentTool::class)->__invoke(
            invoice_id: $invoice->getId(),
            amount: 1025.5,
            reference: 'TRX-88',
            method: 'transferencia',
            sales_tax_withheld: 54,
            income_tax_withheld: 100,
            write_off_amount: 0.5,
            write_off_reason: 'bank_fees',
        );

        $this->assertTrue($result['success']);
        $this->assertSame('wire', $result['method']);
        $this->assertSame('paid', $result['document_status']);
        $this->assertEqualsWithDelta(0.0, (float) $result['remaining_balance'], 0.0001);
        $this->assertEqualsWithDelta(1025.5, (float) Payment::findOrFail($result['payment_id'])->amount_native, 0.0001);
        $this->assertArrayNotHasKey('customer_money_on_account', $result);
    }

    public function test_a_write_off_over_the_limit_is_a_readable_refusal_and_nothing_is_applied(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Tool Write Off Customer'), 500.0);

        $result = $this->tool(ApplyArPaymentTool::class)->__invoke(
            invoice_id: $invoice->getId(),
            amount: 480,
            reference: 'TRX-89',
            write_off_amount: 20,
        );

        $this->assertFalse($result['success']);
        $this->assertFalse($result['applied']);
        $this->assertStringContainsString('may write off at most 1.00', $result['error']);
        $this->assertEqualsWithDelta(500.0, (float) $invoice->refresh()->balance_due_native, 0.0001);
    }

    public function test_an_unknown_write_off_reason_applies_nothing(): void
    {
        $invoice = $this->issueTestInvoice($this->seedTestOrganization('Tool Bad Reason Customer'), 100.0);

        $result = $this->tool(ApplyArPaymentTool::class)->__invoke(
            invoice_id: $invoice->getId(),
            amount: 99.5,
            reference: 'TRX-90',
            write_off_amount: 0.5,
            write_off_reason: 'because',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_write_off_reason', $result['reason']);
        $this->assertEqualsWithDelta(100.0, (float) $invoice->refresh()->balance_due_native, 0.0001);
    }

    public function test_money_beyond_the_invoice_stays_on_account_then_pays_another_invoice_and_is_refunded(): void
    {
        $customer = $this->seedTestOrganization('Tool Credit Customer');
        $first = $this->issueTestInvoice($customer, 100.0);

        $refused = $this->tool(ApplyArPaymentTool::class)->__invoke(
            invoice_id: $first->getId(),
            amount: 150,
            reference: 'CHK-1',
        );
        $this->assertFalse($refused['success'], 'More than the balance needs the person to agree to keep it.');

        $paid = $this->tool(ApplyArPaymentTool::class)->__invoke(
            invoice_id: $first->getId(),
            amount: 150,
            reference: 'CHK-1',
            keep_excess_as_credit: true,
        );
        $this->assertTrue($paid['success']);
        $this->assertEqualsWithDelta(50.0, (float) $paid['customer_money_on_account'], 0.0001);

        $listed = $this->tool(ListCustomerMoneyOnAccountTool::class)->__invoke(customer_id: $customer->getId());
        $this->assertSame(1, $listed['count']);
        $this->assertSame('overpayment', $listed['money_on_account'][0]['kind']);
        $this->assertEqualsWithDelta(50.0, (float) $listed['left_by_currency']['USD'], 0.0001);

        $second = $this->issueTestInvoice($customer, 30.0);
        $applied = $this->tool(ApplyCustomerMoneyOnAccountTool::class)->__invoke(
            invoice_id: $second->getId(),
            payment_id: $paid['payment_id'],
            amount: 30,
        );
        $this->assertTrue($applied['success']);
        $this->assertSame('paid', $applied['document_status']);
        $this->assertEqualsWithDelta(20.0, (float) $applied['left_on_account'], 0.0001);

        $stranger = $this->issueTestInvoice($this->seedTestOrganization('Tool Other Customer'), 10.0);
        $wrongCustomer = $this->tool(ApplyCustomerMoneyOnAccountTool::class)->__invoke(
            invoice_id: $stranger->getId(),
            payment_id: $paid['payment_id'],
            amount: 10,
        );
        $this->assertSame('denied', $wrongCustomer['outcome']);
        $this->assertStringContainsString('is not a credit of the customer', $wrongCustomer['error']);

        $tooMuch = $this->tool(RefundCustomerMoneyOnAccountTool::class)->__invoke(
            payment_id: $paid['payment_id'],
            amount: 25,
            reference: 'RF-1',
        );
        $this->assertSame('denied', $tooMuch['outcome']);

        $refund = $this->tool(RefundCustomerMoneyOnAccountTool::class)->__invoke(
            payment_id: $paid['payment_id'],
            amount: 20,
            reference: 'RF-2',
            method: 'wire',
        );
        $this->assertTrue($refund['success']);
        $this->assertEqualsWithDelta(0.0, (float) $refund['left_on_account'], 0.0001);
        $this->assertSame(
            PaymentDirectionEnum::OUTBOUND,
            Payment::findOrFail($refund['refund_payment_id'])->direction
        );

        $empty = $this->tool(ListCustomerMoneyOnAccountTool::class)->__invoke(customer_id: $customer->getId());
        $this->assertSame(0, $empty['count']);
    }

    public function test_a_prepayment_waits_on_account_and_then_pays_the_invoice(): void
    {
        $customer = $this->seedTestOrganization('Tool Prepaying Customer');

        $prepaid = $this->tool(RecordCustomerPrepaymentTool::class)->__invoke(
            amount: 200,
            currency: 'USD',
            reference: 'DEP-1',
            customer_id: $customer->getId(),
            method: 'bank transfer',
            paid_on: '2026-06-18',
        );
        $this->assertTrue($prepaid['success']);
        $this->assertSame('wire', $prepaid['method']);

        $listed = $this->tool(ListCustomerMoneyOnAccountTool::class)->__invoke(customer_id: $customer->getId());
        $this->assertSame('prepayment', $listed['money_on_account'][0]['kind']);
        $this->assertSame('2026-06-18', $listed['money_on_account'][0]['received_on']);

        $invoice = $this->issueTestInvoice($customer, 200.0);
        $applied = $this->tool(ApplyCustomerMoneyOnAccountTool::class)->__invoke(
            invoice_id: $invoice->getId(),
            payment_id: $prepaid['payment_id'],
            amount: 200,
        );
        $this->assertSame('paid', $applied['document_status']);
    }

    public function test_a_bad_date_or_method_records_no_prepayment(): void
    {
        $customer = $this->seedTestOrganization('Tool Bad Input Customer');
        $tool = $this->tool(RecordCustomerPrepaymentTool::class);

        $badDate = $tool->__invoke(
            amount: 50,
            currency: 'USD',
            reference: 'D-1',
            customer_id: $customer->getId(),
            paid_on: 'last week sometime',
        );
        $badMethod = $tool->__invoke(
            amount: 50,
            currency: 'USD',
            reference: 'D-2',
            customer_id: $customer->getId(),
            method: 'barter',
        );

        $this->assertSame('invalid_args', $badDate['outcome']);
        $this->assertSame('invalid_args', $badMethod['outcome']);
        $this->assertSame(
            0,
            $this->tool(ListCustomerMoneyOnAccountTool::class)->__invoke(customer_id: $customer->getId())['count']
        );
    }

    public function test_money_on_account_of_another_company_is_not_found(): void
    {
        $customer = $this->seedTestOrganization('Tool Foreign Credit Customer');
        $paid = $this->tool(ApplyArPaymentTool::class)->__invoke(
            invoice_id: $this->issueTestInvoice($customer, 100.0)->getId(),
            amount: 140,
            reference: 'CHK-9',
            keep_excess_as_credit: true,
        );
        $invoice = $this->issueTestInvoice($customer, 40.0);
        Payment::query()
            ->whereKey($paid['payment_id'])
            ->update(['companies_id' => $this->company->getId() + 1_000_000]);

        $applied = $this->tool(ApplyCustomerMoneyOnAccountTool::class)->__invoke(
            invoice_id: $invoice->getId(),
            payment_id: $paid['payment_id'],
            amount: 40,
        );
        $refund = $this->tool(RefundCustomerMoneyOnAccountTool::class)->__invoke(
            payment_id: $paid['payment_id'],
            amount: 40,
            reference: 'RF-9',
        );

        $this->assertSame('not_found', $applied['outcome']);
        $this->assertSame('not_found', $refund['outcome']);
        $this->assertEqualsWithDelta(40.0, (float) $invoice->refresh()->balance_due_native, 0.0001);
    }

    public function test_an_app_key_cannot_widen_accounting_lookups_to_another_company(): void
    {
        $customer = $this->seedTestOrganization('Foreign App Key Customer');
        $payment = new CreateScribePaymentAction(
            app: $this->kanvasApp,
            company: $this->company,
            amountNative: 100.0,
            currency: 'USD',
            direction: PaymentDirectionEnum::INBOUND,
            method: PaymentMethodEnum::MANUAL,
            metadata: [
                CustomerCreditService::METADATA_KEY => CustomerCreditService::marker(
                    $customer->getId(),
                    AccountSubTypeEnum::CUSTOMER_PREPAYMENTS
                ),
            ],
        )->execute();
        $payment->companies_id = $this->company->getId() + 1_000_000;
        $payment->saveOrFail();
        $invoice = $this->issueTestInvoice($customer, 100.0);
        $invoice->newQuery()->whereKey($invoice->getId())->update(['companies_id' => $payment->companies_id]);

        $branch = app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null;
        $key = app()->bound(AppKey::class) ? app(AppKey::class) : null;
        app()->instance(AppKey::class, new AppKey());
        app()->offsetUnset(CompaniesBranches::class);

        try {
            $result = $this->tool(RefundCustomerMoneyOnAccountTool::class)->__invoke(
                payment_id: $payment->getId(),
                amount: 10,
                reference: 'FOREIGN-PAYMENT',
            );
            $found = $this->tool(FindInvoiceTool::class)->__invoke(invoice_number: $invoice->invoice_number);
            $credits = new CustomerCreditQuery()->available(null, ['customer_organization_id' => $customer->getId()]);
        } finally {
            app()->forgetInstance(AppKey::class);

            if ($key !== null) {
                app()->instance(AppKey::class, $key);
            }

            if ($branch !== null) {
                app()->instance(CompaniesBranches::class, $branch);
            }
        }

        $this->assertSame('not_found', $result['outcome']);
        $this->assertFalse($found['found']);
        $this->assertCount(0, $credits, 'The customer-credit query must stay inside the acting company.');
    }

    public function test_an_app_key_cannot_book_a_prepayment_on_another_companys_customer(): void
    {
        $customer = $this->seedTestOrganization('Foreign Prepayment Customer');
        $customer->newQuery()
            ->whereKey($customer->getId())
            ->update(['companies_id' => $this->company->getId() + 1_000_000]);

        $branch = app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null;
        $key = app()->bound(AppKey::class) ? app(AppKey::class) : null;
        app()->instance(AppKey::class, new AppKey());
        app()->offsetUnset(CompaniesBranches::class);

        try {
            $byId = $this->tool(RecordCustomerPrepaymentTool::class)->__invoke(
                amount: 75,
                currency: 'USD',
                reference: 'FOREIGN-DEP-1',
                customer_id: $customer->getId(),
            );
            $byName = $this->tool(RecordCustomerPrepaymentTool::class)->__invoke(
                amount: 75,
                currency: 'USD',
                reference: 'FOREIGN-DEP-2',
                customer_name: 'Foreign Prepayment Customer',
            );
        } finally {
            app()->forgetInstance(AppKey::class);

            if ($key !== null) {
                app()->instance(AppKey::class, $key);
            }

            if ($branch !== null) {
                app()->instance(CompaniesBranches::class, $branch);
            }
        }

        $this->assertStringContainsString('No organization found with id', $byId['error']);
        $this->assertStringContainsString('No organization found matching', $byName['error']);
        $this->assertFalse(
            Payment::query()->whereIn('reference', ['FOREIGN-DEP-1', 'FOREIGN-DEP-2'])->exists(),
            'No prepayment is booked for a customer of another company.'
        );
    }

    public function test_the_tools_key_their_run_budget_by_inputs(): void
    {
        $this->assertRunKeyFollowsInputs(new ListCustomerMoneyOnAccountTool());
        $this->assertRunKeyFollowsInputs(new ApplyCustomerMoneyOnAccountTool());
        $this->assertRunKeyFollowsInputs(new RecordCustomerPrepaymentTool());
        $this->assertRunKeyFollowsInputs(new RefundCustomerMoneyOnAccountTool());
    }

    /**
     * @template T of Tool
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function tool(string $class): Tool
    {
        return new $class()->withContext($this->kanvasApp, $this->company, static::$cachedUser);
    }
}
