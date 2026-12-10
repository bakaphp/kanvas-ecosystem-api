<?php

declare(strict_types=1);

namespace Tests\Scribe\PaymentReceipts;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Support\Facades\Mail;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\SendPaymentReceiptTool;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Notifications\KanvasMailable;
use Kanvas\Scribe\Delivery\Services\BillingContactResolverService;
use Kanvas\Scribe\Invoices\Actions\AllocateInvoicePaymentAction;
use Kanvas\Scribe\PaymentReceipts\Actions\CreatePaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\Actions\SendPaymentReceiptAction;
use Kanvas\Scribe\PaymentReceipts\DataTransferObject\PaymentReceipt as PaymentReceiptData;
use Kanvas\Scribe\PaymentReceipts\Enums\TransferScopeEnum;
use Kanvas\Scribe\PaymentReceipts\Models\PaymentReceipt;
use Kanvas\Scribe\PaymentReceipts\Services\PaymentReceiptPdfService;
use Kanvas\Scribe\Payments\Enums\PaymentMethodEnum;
use Kanvas\Scribe\Payments\Enums\PaymentStatusEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Tests\Scribe\ScribeTestCase;
use Tests\Traits\AssertsToolRunKeys;

class SendPaymentReceiptTest extends ScribeTestCase
{
    use AssertsToolRunKeys;

    private const string SEND = '
        mutation ($id: ID!, $recipients: [String!], $message: String) {
            sendScribePaymentReceipt(id: $id, recipients: $recipients, message: $message) {
                id
                sent_at
                sent_to
            }
        }';

    protected function afterScribeSetUp(): void
    {
        Mail::fake();
        SafeUrlFetcher::fake(static fn (string $url): string => '%PDF-test');
    }

    public function test_the_receipt_is_emailed_as_a_pdf_in_english_and_the_send_is_recorded(): void
    {
        $receipt = $this->receiptFor($this->seedTestOrganization('Emailed Receipt Customer'));

        $sent = $this->send($receipt, ['ap@customer.example.test', ' ap@customer.example.test '], 'Thanks, Ana.');

        Mail::assertSent(
            KanvasMailable::class,
            fn (KanvasMailable $mail): bool => $mail->hasTo('ap@customer.example.test')
                && $mail->subject === "Payment receipt {$receipt->receipt_number} from {$this->company->name}"
                && count($mail->rawAttachments) === 1
                && $mail->rawAttachments[0]['name'] === 'receipt.pdf'
                && $mail->rawAttachments[0]['data'] === '%PDF-test'
        );
        $this->assertSame('ap@customer.example.test', $sent->sent_to);
        $this->assertNotNull($sent->sent_at);
        $this->assertTrue(
            Event::query()
                ->where('event_type', 'accounting.payment_receipt.sent')
                ->where('source_entity_id', $receipt->getId())
                ->exists()
        );
    }

    public function test_a_sent_receipt_can_be_sent_again_to_another_contact(): void
    {
        $receipt = $this->receiptFor($this->seedTestOrganization('Resent Receipt Customer'));

        $this->send($receipt, ['first@customer.example.test']);
        $again = $this->send($receipt, ['second@customer.example.test']);

        Mail::assertSentCount(2);
        $this->assertSame('second@customer.example.test', $again->sent_to);
    }

    public function test_with_no_address_it_goes_to_the_customers_billing_contacts(): void
    {
        $customer = $this->seedTestOrganization('Billing Contact Receipt Customer');
        $this->contactOf($customer, 'billing@customer.example.test', billing: true);
        $this->contactOf($customer, 'sales@customer.example.test', billing: false);
        $receipt = $this->receiptFor($customer);

        $this->graphQL(self::SEND, ['id' => $receipt->getId()])
            ->assertSuccessful()
            ->assertJsonPath('data.sendScribePaymentReceipt.sent_to', 'billing@customer.example.test');

        Mail::assertSent(
            KanvasMailable::class,
            static fn (KanvasMailable $mail): bool => $mail->hasTo('billing@customer.example.test')
                && ! $mail->hasTo('sales@customer.example.test')
        );
    }

    public function test_the_screen_sends_to_the_addresses_the_person_typed(): void
    {
        $receipt = $this->receiptFor($this->seedTestOrganization('Typed Address Receipt Customer'));

        $this->graphQL(self::SEND, [
            'id' => $receipt->getId(),
            'recipients' => ['owner@customer.example.test', 'cfo@customer.example.test'],
            'message' => 'As requested.',
        ])
            ->assertSuccessful()
            ->assertJsonPath(
                'data.sendScribePaymentReceipt.sent_to',
                'owner@customer.example.test, cfo@customer.example.test'
            );
    }

    public function test_no_address_and_no_billing_contact_is_refused_with_the_reason(): void
    {
        $receipt = $this->receiptFor($this->seedTestOrganization('No Contact Receipt Customer'));

        $this->graphQL(self::SEND, ['id' => $receipt->getId()])
            ->assertGraphQLErrorMessage(
                'No Contact Receipt Customer has no billing contact with an email on file. '
                . 'Give the address to send the receipt to.'
            );

        Mail::assertNothingSent();
        $this->assertNull($receipt->fresh()->sent_at);
    }

    public function test_a_receipt_of_another_company_is_not_found(): void
    {
        $receipt = $this->receiptFor($this->seedTestOrganization('Foreign Send Receipt Customer'));
        PaymentReceipt::query()->whereKey($receipt->getId())->update([
            'companies_id' => $this->company->getId() + 1_000_000,
        ]);

        $response = $this->graphQL(self::SEND, [
            'id' => $receipt->getId(),
            'recipients' => ['ap@customer.example.test'],
        ]);

        $this->assertNotEmpty($response->json('errors'));
        Mail::assertNothingSent();
    }

    public function test_a_receipt_of_a_reversed_payment_is_not_sent(): void
    {
        $receipt = $this->receiptFor($this->seedTestOrganization('Reversed Send Receipt Customer'));
        Payment::query()->whereKey($receipt->payment_id)->update(['status' => PaymentStatusEnum::REVERSED->value]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is for a payment that is reversed');

        $this->send($receipt->fresh(), ['ap@customer.example.test']);
    }

    public function test_the_agent_sends_only_to_a_contact_on_file_for_the_customer(): void
    {
        $customer = $this->seedTestOrganization('Closed Set Receipt Customer');
        $this->contactOf($customer, 'ap@closed-set.example.test', billing: false);
        $this->contactOf(
            $this->seedTestOrganization('Another Receipt Customer'),
            'ap@another.example.test',
            billing: false
        );
        $receipt = $this->receiptFor($customer);

        foreach (['stranger@nowhere.example.test', 'ap@another.example.test'] as $outside) {
            $result = $this->tool()->__invoke(
                receipt_id: $receipt->getId(),
                to: ['ap@closed-set.example.test', $outside]
            );

            $this->assertFalse($result['sent']);
            $this->assertFalse($result['success']);
            $this->assertSame('denied', $result['outcome']);
            $this->assertSame('recipient_not_allowed', $result['reason']);
            $this->assertSame([$outside], $result['refused']);
        }

        Mail::assertNothingSent();
        $this->assertNull($receipt->fresh()->sent_at);

        $result = $this->tool()->__invoke(receipt_id: $receipt->getId(), to: ['ap@closed-set.example.test']);

        $this->assertTrue($result['sent']);
        $this->assertSame('ap@closed-set.example.test', $result['sent_to']);
    }

    public function test_the_agent_with_no_address_sends_to_the_billing_contacts(): void
    {
        $customer = $this->seedTestOrganization('Agent Billing Receipt Customer');
        $this->contactOf($customer, 'billing@agent-customer.example.test', billing: true);
        $receipt = $this->receiptFor($customer);

        $result = $this->tool()->__invoke(receipt_id: $receipt->getId());

        $this->assertTrue($result['sent']);
        $this->assertSame('billing@agent-customer.example.test', $result['sent_to']);
    }

    public function test_the_agent_is_told_when_the_receipt_does_not_exist(): void
    {
        $result = $this->tool()->__invoke(receipt_id: 999_999_999, to: ['ap@customer.example.test']);

        $this->assertFalse($result['sent']);
        $this->assertSame('not_found', $result['outcome']);
        $this->assertSame('receipt_not_found', $result['reason']);
    }

    public function test_the_send_tool_keys_its_run_budget_by_inputs(): void
    {
        $this->assertRunKeyFollowsInputs(new SendPaymentReceiptTool());
    }

    /**
     * @param list<string> $recipients
     */
    private function send(PaymentReceipt $receipt, array $recipients, ?string $message = null): PaymentReceipt
    {
        return new SendPaymentReceiptAction(
            receipt: $receipt,
            user: static::$cachedUser,
            recipients: $recipients,
            message: $message,
        )->execute();
    }

    private function tool(): SendPaymentReceiptTool
    {
        return new SendPaymentReceiptTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);
    }

    /** A receipt whose PDF is already stored, so sending it needs neither the PDF binary nor the network. */
    private function receiptFor(Organization $customer): PaymentReceipt
    {
        $invoice = $this->issueTestInvoice($customer, 500.0);
        $allocation = new AllocateInvoicePaymentAction(
            invoice: $invoice,
            amountNative: 500.0,
            method: PaymentMethodEnum::WIRE,
            user: static::$cachedUser,
        )->execute();

        $receipt = new CreatePaymentReceiptAction(
            new PaymentReceiptData(
                app: $this->kanvasApp,
                company: $this->company,
                user: static::$cachedUser,
                payment: $allocation->payment,
                receivingBank: 'Banco BHD',
                transferScope: TransferScopeEnum::NATIONAL,
            )
        )->execute();
        $receipt->addFileFromUrl('https://example.test/receipts/receipt.pdf', PaymentReceiptPdfService::FIELD_NAME);

        return $receipt;
    }

    private function contactOf(Organization $customer, string $email, bool $billing): People
    {
        $person = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $person->contacts()->delete();
        $person->addEmail($email);
        $customer->addPeople($person);

        if ($billing) {
            new BillingContactResolverService()->markBillingContact($person, $customer);
        }

        return $person;
    }
}
