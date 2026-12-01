<?php

declare(strict_types=1);

namespace Tests\Connectors\Stripe;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Kanvas\ActionEngine\Actions\Models\Action;
use Kanvas\ActionEngine\Actions\Models\CompanyAction;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\ActionEngine\Pipelines\Models\Pipeline;
use Kanvas\ActionEngine\Pipelines\Models\PipelineStage;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Connectors\Stripe\Enums\CustomFieldEnum;
use Kanvas\Connectors\Stripe\Webhooks\StripePaymentLinkWebhookJob;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\Invoices\Actions\ImportInvoiceFromExternalAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Ledger\Enums\JournalEntryOriginEnum;
use Kanvas\Scribe\Ledger\Models\JournalEntry;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Social\Messages\Actions\AssociateMessageToSystemModule;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Souk\Orders\Enums\OrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Actions\ProcessWebhookAttemptAction;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;
use Spatie\LaravelData\DataCollection;
use Tests\TestCase;

final class StripePaymentLinkWebhookJobTest extends TestCase
{
    private const string SECRET = 'whsec_payment_link_secret';
    private const string ACTION = 'get-deposit';
    private const string PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    private Apps $kanvasApp;
    private Companies $company;
    private Users $kanvasUser;
    private ReceiverWebhook $receiver;
    private PipelineStage $submittedStage;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->kanvasApp = app(Apps::class);
        $this->kanvasUser = auth()->user();
        $this->company = $this->kanvasUser->getCurrentCompany();

        $action = WorkflowAction::firstOrCreate(
            ['model_name' => StripePaymentLinkWebhookJob::class],
            ['name' => 'StripePaymentLinkWebhookJob'],
        );

        $this->receiver = ReceiverWebhook::factory()
            ->app($this->kanvasApp->getId())
            ->user($this->kanvasUser->getId())
            ->company($this->company->getId())
            ->create([
                'action_id' => $action->getId(),
                'configuration' => [],
            ]);
    }

    public function testPaidCheckoutMarksTheDepositSubmitted(): void
    {
        $sentMessage = $this->sendDepositLink('plink_paid');

        $result = $this->dispatchCheckout('plink_paid', 'cs_paid');

        $submitted = $this->submittedEngagementsFor($sentMessage);
        $this->assertCount(1, $submitted, $result['message']);
        $this->assertSame($sentMessage->getId(), Message::getById($submitted->first()->message_id)->parent_id);
        $this->assertSame('cs_paid', $sentMessage->fresh()->get(CustomFieldEnum::STRIPE_CHECKOUT_SESSION_ID->value));
    }

    public function testRedeliveredCheckoutDoesNotSubmitTwice(): void
    {
        $sentMessage = $this->sendDepositLink('plink_redelivered');

        $this->dispatchCheckout('plink_redelivered', 'cs_redelivered');
        $result = $this->dispatchCheckout('plink_redelivered', 'cs_redelivered');

        $this->assertStringContainsString('already processed', $result['message']);
        $this->assertCount(1, $this->submittedEngagementsFor($sentMessage));
    }

    public function testUnpaidCheckoutIsNotSubmitted(): void
    {
        $sentMessage = $this->sendDepositLink('plink_unpaid');

        $result = $this->dispatchCheckout('plink_unpaid', 'cs_unpaid', paymentStatus: 'unpaid');

        $this->assertStringContainsString('not paid', $result['message']);
        $this->assertCount(0, $this->submittedEngagementsFor($sentMessage));
    }

    public function testCheckoutWithoutPaymentLinkDoesNotMatchAnyDeposit(): void
    {
        $sentMessage = $this->sendDepositLink('plink_untouched');

        $result = $this->dispatchCheckout(null, 'cs_plain_checkout');

        $this->assertSame('Checkout session has no payment link', $result['message']);
        $this->assertCount(0, $this->submittedEngagementsFor($sentMessage));
    }

    public function testSharedAccountReceiverResolvesTheCompanyFromTheLead(): void
    {
        $this->shareReceiverAcrossApp();
        $sentMessage = $this->sendDepositLink('plink_shared');
        $leadId = Engagement::where('message_id', $sentMessage->getId())->firstOrFail()->leads_id;

        $this->dispatchCheckout('plink_shared', 'cs_shared', metadata: ['leads_id' => (string) $leadId]);

        $this->assertCount(1, $this->submittedEngagementsFor($sentMessage));
    }

    public function testSharedAccountReceiverIgnoresASessionWithoutALead(): void
    {
        $this->shareReceiverAcrossApp();
        $sentMessage = $this->sendDepositLink('plink_shared_no_lead');

        $result = $this->dispatchCheckout('plink_shared_no_lead', 'cs_shared_no_lead');

        $this->assertStringContainsString('No lead found', $result['message']);
        $this->assertCount(0, $this->submittedEngagementsFor($sentMessage));
    }

    public function testCheckoutOnANonLeadEngagementIsSkipped(): void
    {
        $sentMessage = $this->sendDepositLink('plink_non_lead');
        Engagement::where('message_id', $sentMessage->getId())->update([
            'leads_id' => null,
            'entity_type' => 'scribe_invoice',
            'entity_id' => 1,
        ]);

        $result = $this->dispatchCheckout('plink_non_lead', 'cs_non_lead');

        $this->assertStringContainsString('not a lead', $result['message']);
        $this->assertNull($sentMessage->fresh()->get(CustomFieldEnum::STRIPE_CHECKOUT_SESSION_ID->value));
    }

    public function testAPaidInvoiceLinkBooksThePaymentOnceWithNoJournalEntry(): void
    {
        $invoice = $this->importedInvoice(500.0);
        $metadata = ['invoice_id' => (string) $invoice->getId(), 'company_id' => (string) $this->company->getId()];
        $sessionId = 'cs_invoice_' . uniqid();

        $first = $this->dispatchCheckout('plink_invoice', $sessionId, metadata: $metadata);
        $second = $this->dispatchCheckout('plink_invoice', $sessionId, metadata: $metadata);

        $invoice->refresh();
        $this->assertSame(InvoiceDocumentStatusEnum::PAID, $invoice->document_status, $first['message']);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->balance_due_native, 0.001);
        $this->assertStringContainsString('already processed', $second['message']);
        $this->assertSame(1, Payment::query()
            ->where('source', 'stripe')
            ->where('external_id', $sessionId)
            ->count());
        $this->assertSame(0, JournalEntry::query()
            ->where('source_type', 'invoice')
            ->where('source_id', $invoice->getId())
            ->count());
    }

    public function testAnInvoiceLinkForAnInvoiceOutsideTheReceiversCompanyIsIgnored(): void
    {
        $invoice = $this->importedInvoice(500.0);
        $invoice->companies_id = $this->company->getId() + 100000;
        $invoice->saveQuietly();

        $result = $this->dispatchCheckout('plink_foreign', 'cs_foreign_' . uniqid(), metadata: [
            'invoice_id' => (string) $invoice->getId(),
            'company_id' => (string) $invoice->companies_id,
        ]);

        $this->assertStringContainsString('No invoice', $result['message']);
        $this->assertSame(InvoiceDocumentStatusEnum::ISSUED, $invoice->fresh()->document_status);
    }

    public function testAPaidStripeInvoiceFilesItsReceiptOnTheDepositSubmission(): void
    {
        $sentMessage = $this->sendDepositLink('plink_receipt');
        $this->dispatchCheckout('plink_receipt', 'cs_receipt');

        $result = $this->dispatchInvoicePaid('in_receipt', $this->depositMetadata($sentMessage));

        $submitted = $this->submittedEngagementsFor($sentMessage);
        $this->assertCount(1, $submitted, $result['message']);
        $this->assertSame(['stripe-receipt-RCPT-in_receipt.pdf'], $this->submittedFileNames($submitted));
        $this->assertSame(
            ['in_receipt'],
            $sentMessage->fresh()->get(CustomFieldEnum::STRIPE_RECEIPT_INVOICE_IDS->value)
        );
    }

    public function testAReceiptBeforeItsCheckoutLeavesOneSubmissionCarryingIt(): void
    {
        $sentMessage = $this->sendDepositLink('plink_receipt_first');
        $this->dispatchInvoicePaid('in_receipt_first', $this->depositMetadata($sentMessage));

        $this->dispatchCheckout('plink_receipt_first', 'cs_receipt_first');

        $submitted = $this->submittedEngagementsFor($sentMessage);
        $this->assertCount(1, $submitted);
        $this->assertSame(['stripe-receipt-RCPT-in_receipt_first.pdf'], $this->submittedFileNames($submitted));
        $this->assertSame(
            'cs_receipt_first',
            $sentMessage->fresh()->get(CustomFieldEnum::STRIPE_CHECKOUT_SESSION_ID->value)
        );
    }

    public function testARedeliveredStripeInvoiceFilesTheReceiptOnce(): void
    {
        $sentMessage = $this->sendDepositLink('plink_receipt_again');
        $metadata = $this->depositMetadata($sentMessage);

        $this->dispatchInvoicePaid('in_receipt_again', $metadata);
        $second = $this->dispatchInvoicePaid('in_receipt_again', $metadata);

        $this->assertStringContainsString('already filed', $second['message']);
        $submitted = $this->submittedEngagementsFor($sentMessage);
        $this->assertCount(1, $submitted);
        $this->assertCount(1, $this->submittedFileNames($submitted));
    }

    public function testAReceiptForAnOrderIsFiledOnTheOrder(): void
    {
        $order = $this->order();

        $result = $this->dispatchInvoicePaid('in_order', ['order_id' => (string) $order->getId()]);

        $this->assertSame(['stripe-receipt-RCPT-in_order.pdf'], $this->fileNames($order), $result['message']);
    }

    public function testAReceiptForAScribeInvoiceIsFiledOnTheInvoice(): void
    {
        $invoice = $this->importedInvoice(500.0);

        $result = $this->dispatchInvoicePaid('in_scribe', ['invoice_id' => (string) $invoice->getId()]);

        $this->assertSame(['stripe-receipt-RCPT-in_scribe.pdf'], $this->fileNames($invoice), $result['message']);
    }

    public function testAReceiptForAnotherCompanysRecordIsIgnored(): void
    {
        $order = $this->order();
        $order->companies_id = $this->company->getId() + 100000;
        $order->saveQuietly();

        $result = $this->dispatchInvoicePaid('in_foreign', ['order_id' => (string) $order->getId()]);

        $this->assertStringContainsString('No Kanvas record', $result['message']);
        $this->assertSame([], $this->fileNames($order));
    }

    public function testAReceiptPdfNotHostedByStripeIsNotFetched(): void
    {
        $order = $this->order();

        $result = $this->dispatchInvoicePaid(
            'in_elsewhere',
            ['order_id' => (string) $order->getId()],
            'https://stripe.com.example.org/invoice.pdf'
        );

        $this->assertStringContainsString('not hosted by Stripe', $result['message']);
        $this->assertSame([], $this->fileNames($order));
        Http::assertNothingSent();
    }

    public function testAStripeInvoiceNotBuiltByKanvasIsSkipped(): void
    {
        $result = $this->dispatchInvoicePaid('in_dashboard', []);

        $this->assertStringContainsString('not linked to a Kanvas record', $result['message']);
        $this->assertNull($result['response']);
    }

    public function testReceiverWithoutSecretTrustsUnsignedRequests(): void
    {
        $this->assertTrue(StripePaymentLinkWebhookJob::authenticateRequest(
            $this->request('{}', signature: null),
            $this->receiver,
        ));
    }

    public function testReceiverWithSecretRejectsUnsignedAndForgedRequests(): void
    {
        $this->receiver->configuration = [ConfigurationEnum::STRIPE_WEBHOOK_SECRET->value => self::SECRET];
        $this->receiver->saveOrFail();

        $raw = json_encode($this->checkoutEvent('plink_x', 'cs_x', 'paid'));

        $this->assertFalse(StripePaymentLinkWebhookJob::authenticateRequest($this->request($raw, signature: null), $this->receiver));
        $this->assertFalse(StripePaymentLinkWebhookJob::authenticateRequest(
            $this->request($raw, $this->sign($raw, 'whsec_someone_else')),
            $this->receiver,
        ));
        $this->assertTrue(StripePaymentLinkWebhookJob::authenticateRequest(
            $this->request($raw, $this->sign($raw, self::SECRET)),
            $this->receiver,
        ));
    }

    /**
     * Mirrors what CreateEngagementAction leaves behind for a sent get-deposit link, without calling Stripe.
     */
    private function sendDepositLink(string $paymentLinkId): Message
    {
        $lead = Lead::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create();
        $lead->leads_owner_id = $this->kanvasUser->getId();
        $lead->users_id = $this->kanvasUser->getId();
        $lead->saveQuietly();
        $lead->refresh();

        $pipeline = Pipeline::firstOrCreate([
            'slug' => self::ACTION,
            'companies_id' => $this->company->getId(),
            'apps_id' => $this->kanvasApp->getId(),
        ], [
            'users_id' => $this->kanvasUser->getId(),
            'name' => 'Get Deposit',
            'weight' => 0,
        ]);

        $sentStage = PipelineStage::firstOrCreate(
            ['pipelines_id' => $pipeline->getId(), 'slug' => ActionStatusEnum::SENT->value],
            ['name' => 'Sent', 'weight' => 0],
        );
        $this->submittedStage = PipelineStage::firstOrCreate(
            ['pipelines_id' => $pipeline->getId(), 'slug' => ActionStatusEnum::SUBMITTED->value],
            ['name' => 'Submitted', 'weight' => 1],
        );

        $action = Action::firstOrCreate(['slug' => self::ACTION], [
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->kanvasUser->getId(),
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Get Deposit',
        ]);

        $branch = $this->company->defaultBranch ?? $this->company->branch()->firstOrFail();
        $companyAction = CompanyAction::firstOrCreate([
            'actions_id' => $action->getId(),
            'companies_id' => $this->company->getId(),
            'apps_id' => $this->kanvasApp->getId(),
        ], [
            'users_id' => $this->kanvasUser->getId(),
            'companies_branches_id' => $branch->getId(),
            'pipelines_id' => $pipeline->getId(),
            'name' => 'Get Deposit',
        ]);

        $message = Message::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create([
                'message' => [
                    'verb' => self::ACTION,
                    'status' => ActionStatusEnum::SENT->value,
                    'data' => ['amount' => 500],
                ],
            ]);
        $message->set(CustomFieldEnum::STRIPE_PAYMENT_LINK_ID->value, $paymentLinkId);

        // Engagement observers render the stage notification from the message's entity.
        new AssociateMessageToSystemModule(
            $message,
            SystemModulesRepository::getByModelName(Lead::class, $this->kanvasApp),
            $lead->getId()
        )->execute();

        Engagement::create([
            'companies_id' => $this->company->getId(),
            'apps_id' => $this->kanvasApp->getId(),
            'users_id' => $this->kanvasUser->getId(),
            'leads_id' => $lead->getId(),
            'people_id' => $lead->people_id,
            'companies_actions_id' => $companyAction->getId(),
            'message_id' => $message->getId(),
            'slug' => self::ACTION,
            'entity_uuid' => fake()->uuid(),
            'pipelines_stages_id' => $sentStage->getId(),
        ]);

        return $message;
    }

    /**
     * An invoice issued in an ERP and imported: the shape a NetSuite invoice payment link is built from.
     */
    private function importedInvoice(float $amount): Invoice
    {
        $externalId = 'EXT-' . uniqid();

        return new ImportInvoiceFromExternalAction(
            data: new InvoiceData(
                app: $this->kanvasApp,
                company: $this->company,
                billable: Organization::create([
                    'apps_id' => $this->kanvasApp->getId(),
                    'companies_id' => $this->company->getId(),
                    'users_id' => $this->kanvasUser->getId(),
                    'name' => 'The Art Supply Depo ' . $externalId,
                    'address' => '',
                    'total_employees' => 0,
                ]),
                lines: new DataCollection(InvoiceLineData::class, [
                    new InvoiceLineData(description: 'Copic markers', quantity: 1, unit_price_native: $amount),
                ]),
                currency: 'USD',
                fx_rate_to_base: 1.0,
                invoice_number: $externalId,
                source: 'netsuite',
                external_id: $externalId,
                origin: JournalEntryOriginEnum::EXTERNAL,
            ),
            user: $this->kanvasUser,
        )->execute();
    }

    private function order(): Order
    {
        $people = People::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->kanvasUser->getId())
            ->create();

        return Order::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->kanvasUser->getId())
            ->withPeopleId($people->getId())
            ->create([
                'status' => OrderStatusEnum::PENDING->value,
                'total_gross_amount' => 500.0,
                'total_net_amount' => 500.0,
            ]);
    }

    /**
     * What StripePaymentLinkService::createPaymentLink copies from a deposit link onto its Stripe invoice.
     */
    private function depositMetadata(Message $sentMessage): array
    {
        return [
            'leads_id' => (string) Engagement::where('message_id', $sentMessage->getId())->firstOrFail()->leads_id,
            'message_id' => (string) $sentMessage->getId(),
        ];
    }

    /**
     * @param Collection<int, Engagement> $submitted
     *
     * @return array<string>
     */
    private function submittedFileNames(Collection $submitted): array
    {
        return $this->fileNames(Message::getById($submitted->first()->message_id));
    }

    /**
     * @return array<string>
     */
    private function fileNames(Model $record): array
    {
        return $record->fresh()->getFiles()->pluck('name')->all();
    }

    /**
     * @return Collection<int, Engagement>
     */
    private function submittedEngagementsFor(Message $sentMessage): Collection
    {
        $leadId = Engagement::where('message_id', $sentMessage->getId())->firstOrFail()->leads_id;

        return Engagement::where('leads_id', $leadId)
            ->where('pipelines_stages_id', $this->submittedStage->getId())
            ->get();
    }

    private function shareReceiverAcrossApp(): void
    {
        $this->receiver->configuration = [ConfigurationEnum::STRIPE_SHARED_APP_ACCOUNT->value => true];
        $this->receiver->saveOrFail();
    }

    private function dispatchCheckout(
        ?string $paymentLinkId,
        string $sessionId,
        string $paymentStatus = 'paid',
        array $metadata = []
    ): array {
        return $this->dispatchEvent($this->checkoutEvent($paymentLinkId, $sessionId, $paymentStatus, $metadata));
    }

    private function dispatchInvoicePaid(string $invoiceId, array $metadata, ?string $pdfUrl = null): array
    {
        $pdfUrl ??= 'https://pay.stripe.com/invoice/acct_test/' . $invoiceId . '/pdf';
        Http::fake([$pdfUrl => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf'])]);

        return $this->dispatchEvent([
            'id' => 'evt_' . uniqid(),
            'object' => 'event',
            'type' => 'invoice.paid',
            'data' => [
                'object' => [
                    'id' => $invoiceId,
                    'object' => 'invoice',
                    'number' => 'RCPT-' . $invoiceId,
                    'status' => 'paid',
                    'amount_paid' => 50000,
                    'currency' => 'usd',
                    'invoice_pdf' => $pdfUrl,
                    'metadata' => $metadata,
                ],
            ],
        ]);
    }

    private function dispatchEvent(array $event): array
    {
        $raw = json_encode($event);
        $call = new ProcessWebhookAttemptAction($this->receiver, $this->request($raw, $this->sign($raw, self::SECRET)))->execute();

        return new StripePaymentLinkWebhookJob($call)->handle() ?? ['message' => (string) json_encode($call->fresh()->exception)];
    }

    private function checkoutEvent(
        ?string $paymentLinkId,
        string $sessionId,
        string $paymentStatus,
        array $metadata = []
    ): array {
        return [
            'id' => 'evt_' . uniqid(),
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => $sessionId,
                    'object' => 'checkout.session',
                    'payment_link' => $paymentLinkId,
                    'payment_status' => $paymentStatus,
                    'amount_total' => 50000,
                    'metadata' => $metadata,
                ],
            ],
        ];
    }

    private function request(string $raw, ?string $signature): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_STRIPE_SIGNATURE'] = $signature;
        }

        return Request::create(
            'https://localhost/v1/receiver/' . $this->receiver->uuid,
            'POST',
            [],
            [],
            [],
            $server,
            $raw,
        );
    }

    private function sign(string $payload, string $secret): string
    {
        $timestamp = time();

        return "t={$timestamp},v1=" . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    }
}
