<?php

declare(strict_types=1);

namespace Tests\Scribe\PaymentReceipts;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Scribe\Banking\Actions\CreateBankAccountAction;
use Kanvas\Scribe\Banking\DataTransferObject\BankAccount as BankAccountData;
use Kanvas\Scribe\Invoices\Actions\AllocateInvoicePaymentAction;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\PaymentReceipts\Actions\CreatePaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\DataTransferObject\PaymentReceipt as PaymentReceiptData;
use Kanvas\Scribe\PaymentReceipts\Enums\ConfigurationEnum;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use Kanvas\Scribe\PaymentReceipts\Services\PaymentReceiptPdfService;
use Kanvas\Scribe\Payments\Actions\CreateScribePaymentAction;
use Kanvas\Scribe\Payments\Enums\PaymentDirectionEnum;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use PHPUnit\Framework\Attributes\Group;
use Tests\Scribe\ScribeTestCase;

#[Group('serial')]
final class PaymentReceiptTest extends ScribeTestCase
{
    private mixed $originalReceivedBy = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Company settings write through Redis, which DatabaseTransactions never rolls back.
        $this->originalReceivedBy = $this->company->get(ConfigurationEnum::RECEIVED_BY->value);
    }

    protected function tearDown(): void
    {
        $this->originalReceivedBy === null
            ? $this->company->del(ConfigurationEnum::RECEIVED_BY->value)
            : $this->company->set(ConfigurationEnum::RECEIVED_BY->value, $this->originalReceivedBy);

        parent::tearDown();
    }

    public function test_one_receipt_covers_every_invoice_the_payment_paid(): void
    {
        $this->company->set(ConfigurationEnum::RECEIVED_BY->value, 'Test Receiver');
        $customer = $this->seedTestOrganization('Receipt Customer');
        $first = $this->issueTestInvoice($customer, 1000.0);
        $second = $this->issueTestInvoice($customer, 500.0);
        $payment = $this->clearedPayment(1500.0, $first, $second);

        $receipt = $this->issue($payment, payerBank: 'Test Bank', instrumentNumber: '4471');

        $this->assertSame('0000001', $receipt->receipt_number);
        $this->assertSame('Receipt Customer', $receipt->customer_name);
        $this->assertSame(1500.0, $receipt->amount);
        $this->assertSame('Test Receiver', $receipt->received_by);
        $this->assertSame('Test Bank', $receipt->payer_bank);
        $this->assertEquals(
            [$first->getId() => 1000.0, $second->getId() => 500.0],
            collect($receipt->invoices)->pluck('amount', 'invoice_id')->all()
        );
    }

    public function test_asking_twice_returns_the_same_receipt_and_spends_one_number(): void
    {
        $customer = $this->seedTestOrganization('Repeat Receipt Customer');
        $payment = $this->clearedPayment(300.0, $this->issueTestInvoice($customer, 300.0));
        $other = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));

        $first = $this->issue($payment);
        $again = $this->issue($payment);
        $next = $this->issue($other);

        $this->assertSame($first->getId(), $again->getId());
        $this->assertSame('0000001', $first->receipt_number);
        $this->assertSame('0000002', $next->receipt_number);
    }

    public function test_a_payment_that_is_not_confirmed_gets_no_receipt(): void
    {
        $customer = $this->seedTestOrganization('Pending Receipt Customer');
        $payment = $this->clearedPayment(200.0, $this->issueTestInvoice($customer, 200.0));
        $payment->status = PaymentStatusEnum::PENDING;
        $payment->save();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('once the payment is confirmed');

        $this->issue($payment);
    }

    public function test_a_payment_reversed_after_it_was_loaded_gets_no_receipt(): void
    {
        $customer = $this->seedTestOrganization('Reversed Receipt Customer');
        $payment = $this->clearedPayment(200.0, $this->issueTestInvoice($customer, 200.0));
        Payment::query()->whereKey($payment->getId())->update(['status' => PaymentStatusEnum::REVERSED->value]);

        $this->assertSame(PaymentStatusEnum::CLEARED, $payment->status, 'the copy in hand still says cleared');
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is reversed');

        $this->issue($payment);
    }

    public function test_a_payment_we_made_gets_no_receipt(): void
    {
        $payment = $this->newPayment(50.0, PaymentDirectionEnum::OUTBOUND);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not for a payment we made');

        $this->issue($payment);
    }

    public function test_a_payment_applied_to_no_invoice_gets_no_receipt(): void
    {
        $payment = $this->newPayment(50.0, PaymentDirectionEnum::INBOUND);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('not applied to any invoice');

        $this->issue($payment);
    }

    public function test_the_receipt_prints_in_spanish_with_the_amount_in_words(): void
    {
        $customer = $this->seedTestOrganization('Printed Receipt Customer');
        $first = $this->issueTestInvoice($customer, 1000.0);
        $second = $this->issueTestInvoice($customer, 250.5);
        $payment = $this->clearedPayment(1250.5, $first, $second);
        $receipt = $this->issue(
            $payment,
            payerBank: 'Test Bank',
            instrumentNumber: '4471',
            instrumentDate: Carbon::parse('2026-11-20')
        );

        $html = new PaymentReceiptPdfService($receipt)->render();

        $this->assertStringContainsString('Recibo de pago # 0000001', $html);
        $this->assertStringContainsString('Printed Receipt Customer', $html);
        $this->assertStringContainsString('US$1,250.50XXXXX', $html);
        $this->assertStringContainsString('mil doscientos cincuenta dólares con 50/100', $html);
        $this->assertStringContainsString("Pago facts. No. {$first->invoice_number}, {$second->invoice_number}", $html);
        $this->assertStringContainsString('Transferencia', $html);
        $this->assertStringContainsString('20 de noviembre de 2026', $html);
        $this->assertStringContainsString('Transferencia nacional', $html);
        $this->assertStringContainsString('Test Bank', $html);
    }

    public function test_the_breakdown_starts_with_the_receiving_bank_and_names_the_number_by_how_it_was_paid(): void
    {
        $customer = $this->seedTestOrganization('Breakdown Receipt Customer');
        $payment = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));
        $receipt = $this->issue($payment, instrumentNumber: 'REF-889');

        $html = new PaymentReceiptPdfService($receipt)->render();

        $this->assertLessThan(strpos($html, 'Forma de pago'), strpos($html, 'Banco receptor'));
        $this->assertStringContainsString('Banco BHD', $html);
        $this->assertStringContainsString('Número de referencia', $html);
        $this->assertStringContainsString('REF-889', $html);

        $payment->method = PaymentMethodEnum::CHECK;
        $payment->save();
        $this->assertStringContainsString('Cheque No.', new PaymentReceiptPdfService($receipt->refresh())->render());

        $payment->method = PaymentMethodEnum::CASH;
        $payment->save();
        $cash = new PaymentReceiptPdfService($receipt->refresh())->render();
        $this->assertStringContainsString('Efectivo', $cash);
        $this->assertStringNotContainsString('REF-889', $cash);
    }

    public function test_the_header_shows_the_logo_alone_and_the_company_name_only_without_a_logo(): void
    {
        $customer = $this->seedTestOrganization('Header Receipt Customer');
        $payment = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));
        $receipt = $this->issue($payment);

        $this->assertStringContainsString('class="issuer-name"', new PaymentReceiptPdfService($receipt)->render());

        $this->company->addFile(
            $this->createFilesystemRow(extension: 'png', fileType: 'image/png'),
            'photo'
        );
        SafeUrlFetcher::fake(fn (): string => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));

        $withLogo = new PaymentReceiptPdfService($receipt->fresh())->render();

        $this->assertStringContainsString('<img class="logo"', $withLogo);
        $this->assertStringNotContainsString('class="issuer-name"', $withLogo);
    }

    public function test_a_bank_transfer_says_whether_it_was_national_or_international(): void
    {
        $customer = $this->seedTestOrganization('Scope Receipt Customer');
        $payment = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));

        try {
            $this->issue($payment, transferScope: null);
            $this->fail('A bank transfer receipt with no national or international must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('national or international', $e->getMessage());
        }

        $receipt = $this->issue($payment, transferScope: TransferScopeEnum::INTERNATIONAL);

        $this->assertSame(TransferScopeEnum::INTERNATIONAL, $receipt->transfer_scope);
        $this->assertStringContainsString(
            'Transferencia internacional',
            new PaymentReceiptPdfService($receipt)->render()
        );
    }

    public function test_a_cheque_needs_no_transfer_type_and_the_date_is_the_payments_when_none_is_given(): void
    {
        $customer = $this->seedTestOrganization('Cheque Receipt Customer');
        $payment = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));
        $payment->method = PaymentMethodEnum::CHECK;
        $payment->payment_date = Carbon::parse('2026-11-16');
        $payment->save();

        $receipt = $this->issue($payment, transferScope: TransferScopeEnum::NATIONAL);
        $html = new PaymentReceiptPdfService($receipt)->render();

        $this->assertNull($receipt->transfer_scope);
        $this->assertStringContainsString('Cheque No.', $html);
        $this->assertStringContainsString('16 de noviembre de 2026', $html);
        $this->assertStringNotContainsString('Transferencia', $html);
    }

    public function test_a_receipt_with_no_receiving_bank_is_refused_and_spends_no_number(): void
    {
        $customer = $this->seedTestOrganization('No Bank Receipt Customer');
        $payment = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));

        try {
            $this->issue($payment, receivingBank: null);
            $this->fail('A receipt with no receiving bank must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('ask which bank', $e->getMessage());
        }

        $this->assertFalse(PaymentReceipt::query()->where('payment_id', $payment->getId())->exists());
        $this->assertSame('0000001', $this->issue($payment)->receipt_number);
    }

    public function test_the_receiving_bank_comes_from_the_payments_bank_account_when_none_is_given(): void
    {
        $customer = $this->seedTestOrganization('Account Bank Receipt Customer');
        $payment = $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0));
        $payment->bank_account_id = new CreateBankAccountAction(
            data: new BankAccountData(
                app: $this->kanvasApp,
                company: $this->company,
                account_name: 'Receipts account',
                gl_account_id: $this->accountIdBySubType(AccountSubTypeEnum::CASH_CHECKING),
                currency: 'USD',
                institution_name: 'Banco Popular',
                source: 'kanvas',
            ),
            user: static::$cachedUser,
        )->execute()->getId();
        $payment->save();

        $this->assertSame('Banco Popular', $this->issue($payment, receivingBank: null)->receiving_bank);
    }

    public function test_the_person_named_for_this_receipt_beats_the_company_default(): void
    {
        $this->company->set(ConfigurationEnum::RECEIVED_BY->value, 'Company Default');
        $customer = $this->seedTestOrganization('Receiver Receipt Customer');
        $named = $this->issue(
            $this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0)),
            receivedBy: 'Test Receiver'
        );
        $default = $this->issue($this->clearedPayment(50.0, $this->issueTestInvoice($customer, 50.0)));

        $this->assertSame('Test Receiver', $named->received_by);
        $this->assertSame('Company Default', $default->received_by);
    }

    public function test_a_peso_receipt_is_labelled_rd(): void
    {
        $customer = $this->seedTestOrganization('Peso Receipt Customer');
        $receipt = $this->issue($this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0)));
        $receipt->currency = 'DOP';
        $receipt->amount = 2500.0;
        $receipt->save();

        $html = new PaymentReceiptPdfService($receipt)->render();

        $this->assertStringContainsString('RD$2,500.00XXXXX', $html);
        $this->assertStringContainsString('dos mil quinientos pesos con 00/100', $html);
    }

    public function test_the_footer_gives_the_address_then_the_phone_and_the_contact_email(): void
    {
        $this->company->forceFill([
            'address' => 'Test Street 1, Test City',
            'phone' => '809-000-0000',
            'email' => 'receipts@example.test',
        ])->save();
        $customer = $this->seedTestOrganization('Footer Receipt Customer');
        $receipt = $this->issue($this->clearedPayment(100.0, $this->issueTestInvoice($customer, 100.0)));

        $html = new PaymentReceiptPdfService($receipt->refresh())->render();

        $this->assertStringContainsString('Test Street 1, Test City', $html);
        $this->assertStringContainsString('Teléfono: 809-000-0000', $html);
        $this->assertStringContainsString('contacto: <a href="mailto:receipts@example.test">', $html);
    }

    private function issue(
        Payment $payment,
        ?string $receivingBank = 'Banco BHD',
        ?TransferScopeEnum $transferScope = TransferScopeEnum::NATIONAL,
        ?string $payerBank = null,
        ?string $instrumentNumber = null,
        ?Carbon $instrumentDate = null,
        ?string $receivedBy = null,
    ): PaymentReceipt {
        return new CreatePaymentReceiptAction(
            new PaymentReceiptData(
                app: $this->kanvasApp,
                company: $this->company,
                user: static::$cachedUser,
                payment: $payment,
                receivingBank: $receivingBank,
                transferScope: $transferScope,
                payerBank: $payerBank,
                instrumentNumber: $instrumentNumber,
                instrumentDate: $instrumentDate,
                receivedBy: $receivedBy,
            )
        )->execute();
    }

    private function newPayment(float $amount, PaymentDirectionEnum $direction): Payment
    {
        return new CreateScribePaymentAction(
            app: $this->kanvasApp,
            company: $this->company,
            amountNative: $amount,
            currency: 'USD',
            direction: $direction,
            method: PaymentMethodEnum::WIRE,
            user: static::$cachedUser,
            reference: 'TEST-REF',
        )->execute();
    }

    /** One cleared payment spread over the invoices, each paid in full. */
    private function clearedPayment(float $amount, Invoice ...$invoices): Payment
    {
        $payment = $this->newPayment($amount, PaymentDirectionEnum::INBOUND);

        foreach ($invoices as $invoice) {
            new AllocateInvoicePaymentAction(
                invoice: $invoice,
                amountNative: (float) $invoice->total_native,
                method: PaymentMethodEnum::WIRE,
                payment: $payment,
                user: static::$cachedUser,
            )->execute();
        }

        return $payment;
    }
}
