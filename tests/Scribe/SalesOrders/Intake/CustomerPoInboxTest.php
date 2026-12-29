<?php

declare(strict_types=1);

namespace Tests\Scribe\SalesOrders\Intake;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Enums\ToolOutcomeEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\DismissWaitingCustomerPoTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\ListWaitingCustomerPosTool;
use Kanvas\Notifications\Channels\KanvasDatabase;
use Kanvas\Notifications\Models\Notifications;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\PdfIngest\Actions\ProcessAccountingPdfAction;
use Kanvas\Scribe\PdfIngest\Actions\RouteCustomerPoAction;
use Kanvas\Scribe\PdfIngest\DataTransferObject\PdfClassificationResult;
use Kanvas\Scribe\PdfIngest\DataTransferObject\PdfIngestInput;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestDocumentTypeEnum;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\PdfIngest\Exceptions\UnsupportedDocumentTypeException;
use Kanvas\Scribe\PdfIngest\Jobs\ProcessAccountingPdfJob;
use Kanvas\Scribe\PdfIngest\Models\PdfIngestLog;
use Kanvas\Scribe\PdfIngest\Notifications\InboxUnreadDocumentNotification;
use Kanvas\Scribe\SalesOrders\Actions\CancelSalesOrderAction;
use Kanvas\Scribe\SalesOrders\Intake\Actions\ReceiveCustomerPoAction;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoIntakeResult;
use Kanvas\Scribe\SalesOrders\Intake\DataTransferObject\CustomerPoSubmission;
use Kanvas\Scribe\SalesOrders\Intake\Notifications\CustomerPoIntakeNotification;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Scribe\PdfIngest\Stubs\FakePdfClassifier;
use Tests\Scribe\PdfIngest\Stubs\FakePdfContentHasher;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\TestCase;
use Throwable;

/**
 * The PO mailbox is the accounting inbox's pipeline with one job: a customer PO becomes its sales order and the
 * mailbox's owner hears about it; anything else sent there is refused, never filed as a bill. Serial: the ERP
 * choice is an app setting.
 */
#[Group('serial')]
class CustomerPoInboxTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'inventory', 'commerce', 'crm', 'accounting'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustomerPoTenant();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        $this->tearDownCustomerPoTenant();
        parent::tearDown();
    }

    public function testAPoThatNeedsAPersonIsStoredInTheAppAndOtherNoticesAreMailOnly(): void
    {
        $needsReview = new CustomerPoIntakeNotification(
            $this->seller,
            CustomerPoIntakeNotification::NEEDS_REVIEW,
            'A PO needs your review',
            ['Which client is it?'],
        );
        $received = new CustomerPoIntakeNotification($this->seller, CustomerPoIntakeNotification::RECEIVED, 'New PO: SO-1');

        $this->assertSame(['mail', 'database'], $needsReview->channels());
        $this->assertSame(['mail'], $received->channels());

        new KanvasDatabase()->send($this->user, $needsReview);

        $stored = Notifications::query()
            ->where('users_id', $this->user->getId())
            ->where('companies_id', $this->seller->getId())
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('A PO needs your review. Which client is it?', $stored->content);
    }

    public function testAPdfPoBecomesASalesOrderAndTheOwnerIsTold(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);

        $log = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => $this->customer->name,
                'po_number' => '3848',
                'issue_date' => '2026-11-20',
                'line_items' => [
                    ['upc' => $black->barcode, 'description' => 'COPIC SKETCH BLACK', 'qty' => 2, 'quantity_unit' => 'boxes - 6 items', 'unit_price' => 2.90, 'line_total' => 17.40],
                ],
            ],
        ));

        $this->assertSame(PdfIngestStatusEnum::ENTITY_CREATED, $log->status, (string) $log->rejected_reason);
        $this->assertSame(RouteCustomerPoAction::LINKED_ENTITY_TYPE, $log->linked_entity_type);

        $salesOrder = SalesOrder::query()->whereKey($log->linked_entity_id)->firstOrFail();
        $this->assertSame('3848', $salesOrder->customer_po_number);
        $this->assertSame('2026-11-20', $salesOrder->customer_po_date->toDateString());
        $this->assertSame(6.0, (float) $salesOrder->lines()->firstOrFail()->quantity, '"2 boxes - 6 items" is 6 eaches in all.');
        $this->assertSame([], $salesOrder->openDifferenceKeys());
        Notification::assertSentTo($this->user, CustomerPoIntakeNotification::class);
    }

    /**
     * A line with no product has no price of ours, so the order's total is the customer's own: in eaches when
     * the PO states the count and its line total says what the price is for, as written when it does not.
     */
    public function testALineWithNoProductBillsWhatThePoStates(): void
    {
        $log = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => $this->customer->name,
                'po_number' => '3849',
                'line_items' => [
                    [
                        'sku' => 'NOT-OURS-1',
                        'description' => 'Priced per unit',
                        'qty' => 2,
                        'quantity_unit' => '2 boxes - 6 items',
                        'unit_price' => 2.50,
                        'line_total' => 15.00,
                    ],
                    [
                        'sku' => 'NOT-OURS-2',
                        'description' => 'Priced per box',
                        'qty' => 1,
                        'quantity_unit' => '1 box - 3 items',
                        'unit_price' => 12.00,
                        'line_total' => 12.00,
                    ],
                    [
                        'sku' => 'NOT-OURS-3',
                        'description' => 'No line total to tell',
                        'qty' => 1,
                        'quantity_unit' => '1 box - 3 items',
                        'unit_price' => 5.00,
                    ],
                ],
            ],
        ));

        $this->assertSame(PdfIngestStatusEnum::ENTITY_CREATED, $log->status, (string) $log->rejected_reason);
        $salesOrder = SalesOrder::query()->whereKey($log->linked_entity_id)->firstOrFail();
        $lines = $salesOrder->lines()->orderBy('id')->get();

        $this->assertSame([6.0, 3.0, 1.0], $lines->map(fn ($line): float => (float) $line->quantity)->all());
        $this->assertSame([2.5, 4.0, 5.0], $lines->map(fn ($line): float => (float) $line->unit_price)->all());
        $this->assertEqualsWithDelta(15.00 + 12.00 + 5.00, (float) $salesOrder->order_total, 0.001);
        $this->assertSame([null, null, null], $lines->pluck('inventory_variant_id')->all());
        $this->assertSame(2.0, (float) $lines[0]->match['line']['quantity'], 'What the customer wrote is kept.');
        $this->assertSame(
            ['line_1_product', 'line_2_product', 'line_3_product'],
            $salesOrder->openDifferenceKeys()
        );
    }

    public function testAnInvoiceSentToThePoMailboxIsRefusedNotBilled(): void
    {
        $bills = Bill::query()->where('companies_id', $this->seller->getId())->count();

        $log = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::VENDOR_INVOICE,
            confidence: 0.95,
            extracted: ['vendor_name' => 'Some Supplier', 'total' => 100],
        ));

        $this->assertSame(PdfIngestStatusEnum::REJECTED_UNKNOWN, $log->status);
        $this->assertStringContainsString('only takes purchase orders', (string) $log->rejected_reason);
        $this->assertSame($bills, Bill::query()->where('companies_id', $this->seller->getId())->count());
        Notification::assertSentTo($this->user, CustomerPoIntakeNotification::class);
    }

    public function testASpreadsheetIsTakenAsAPoWithoutTheClassifier(): void
    {
        $log = $this->ingest('csv', null);

        $this->assertSame(PdfIngestDocumentTypeEnum::CUSTOMER_PO, $log->document_type);
        $this->assertStringContainsString('csv', (string) $log->classification_reasoning);
    }

    public function testAnUnknownClientIsFlaggedForTheOwner(): void
    {
        $log = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => 'Nobody We Know',
                'line_items' => [['description' => 'Something', 'qty' => 1, 'unit_price' => 1.0]],
            ],
        ), from: 'someone@nowhere.test');

        $this->assertSame(PdfIngestStatusEnum::NEEDS_REVIEW, $log->status);
        $this->assertStringContainsString('Nobody We Know', (string) $log->rejected_reason);
        $this->assertOwnerToldItNeedsReview();
    }

    /**
     * The waiting list only holds customer POs, so a failed read keeps that type: left unknown, the row is on
     * no screen and the owner's email is its only trace.
     */
    public function testAPoThatCouldNotBeReadWaitsForAPersonAndIsReported(): void
    {
        Exceptions::fake();
        $failure = new RuntimeException('Could not connect to AI provider [gemini].');

        $log = $this->ingest('pdf', null, failure: $failure);

        $this->assertSame(PdfIngestStatusEnum::FAILED, $log->status);
        $this->assertSame(PdfIngestDocumentTypeEnum::CUSTOMER_PO, $log->document_type);
        $this->assertContains($log->getKey(), $this->waitingIds());
        Exceptions::assertReported(fn (RuntimeException $reported): bool => $reported === $failure);
        $this->assertOwnerToldItNeedsReview();
        Notification::assertNotSentTo($this->user, InboxUnreadDocumentNotification::class);
    }

    public function testAPoLeftPendingByARunThatDiedIsReadByTheNextOne(): void
    {
        Exceptions::fake();
        $file = $this->file('pdf');
        $dead = $this->pendingRow($file, 'dead-run');
        $po = $this->twoPos($this->variant('4511338002490')->barcode);

        $redelivered = $this->ingest(
            'pdf',
            $po,
            file: $file,
            messageId: 'dead-run'
        );

        $this->assertSame(PdfIngestStatusEnum::PENDING, $redelivered->status);
        $this->assertSame([], $this->standingPoNumbers());

        $log = $this->ingest(
            'pdf',
            $po,
            file: $file,
            messageId: 'dead-run',
            isRetry: true
        );

        $this->assertSame($dead->getKey(), $log->getKey());
        $this->assertSame(PdfIngestStatusEnum::ENTITY_CREATED, $log->status);
        $this->assertSame(['5100', '5101'], $this->standingPoNumbers());
    }

    public function testAPoTheQueueGaveUpOnStopsBeingReadAndWaits(): void
    {
        Exceptions::fake();
        $file = $this->file('pdf');
        $log = $this->pendingRow($file, 'dead-run');
        Notification::fake();

        new ProcessAccountingPdfJob(
            app: $this->kanvasApp,
            company: $this->seller,
            pdf: $file,
            messageId: 'dead-run',
            actingUser: $this->user,
            customerPoInbox: true,
            notifyUser: $this->user,
        )->failed(new RuntimeException('The job was killed.'));

        $this->assertSame(PdfIngestStatusEnum::FAILED, $log->refresh()->status);
        $this->assertContains($log->getKey(), $this->waitingIds());
        $this->assertOwnerToldItNeedsReview();
    }

    public function testAFileTypeNobodyCanReadIsRefusedAndDoesNotWait(): void
    {
        Exceptions::fake();

        $log = $this->ingest('png', null, failure: new UnsupportedDocumentTypeException('image/gif'));

        $this->assertSame(PdfIngestStatusEnum::FAILED, $log->status);
        $this->assertNotContains($log->getKey(), $this->waitingIds());
        Exceptions::assertNothingReported();
    }

    public function testAPoLeftForReviewIsReadAgainWhenItIsSentAgain(): void
    {
        $black = $this->variant('4511338002490');
        $file = $this->file('pdf');
        $po = new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => 'Nobody We Know',
                'line_items' => [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]],
            ],
        );

        $first = $this->ingest(
            'pdf',
            $po,
            from: 'someone@nowhere.test',
            file: $file
        );
        $second = $this->ingest('pdf', $po, file: $file);

        $this->assertSame(PdfIngestStatusEnum::NEEDS_REVIEW, $first->status);
        $this->assertSame(PdfIngestStatusEnum::ENTITY_CREATED, $second->status, (string) $second->rejected_reason);
        $this->assertNotNull($second->linked_entity_id);
        $this->assertSame([], $this->waitingIds(), 'The first email stops waiting once the second is processed.');
        $this->assertSame($second->linked_entity_id, $first->refresh()->linked_entity_id);
    }

    /**
     * Cancelling is how a PO that came in wrong is rejected: its order stays on record, and the same PO, by
     * file or by number, is received again as a new order.
     */
    public function testACancelledOrderLetsTheSamePoBeReceivedAgain(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $file = $this->file('pdf');
        $po = new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => $this->customer->name,
                'po_number' => '4100',
                'line_items' => [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]],
            ],
        );

        $first = $this->ingest('pdf', $po, file: $file);
        $rejected = SalesOrder::query()->whereKey($first->linked_entity_id)->firstOrFail();
        $sentAgain = $this->ingest('pdf', $po, file: $file);

        $this->assertSame(PdfIngestStatusEnum::IGNORED_DUPLICATE, $sentAgain->status);
        $this->assertSame($rejected->getId(), (int) $sentAgain->linked_entity_id);
        $this->assertSame(
            "Already received: this file is sales order {$rejected->order_number}.",
            $sentAgain->rejected_reason
        );

        new CancelSalesOrderAction($rejected, 'The quantities were wrong')->execute();
        $afterCancel = $this->ingest('pdf', $po, file: $file);

        $this->assertSame(
            PdfIngestStatusEnum::ENTITY_CREATED,
            $afterCancel->status,
            (string) $afterCancel->rejected_reason
        );
        $this->assertNotSame($rejected->getId(), (int) $afterCancel->linked_entity_id);
        $received = SalesOrder::query()->whereKey($afterCancel->linked_entity_id)->firstOrFail();
        $this->assertSame('4100', $received->customer_po_number, 'The cancelled order no longer holds the PO number.');
        $this->assertSame('4100', $rejected->fresh()->customer_po_number, 'And it keeps it on record.');
    }

    public function testAWaitingPoIsDismissedAndTheSameFileIsThenReadAgain(): void
    {
        $black = $this->variant('4511338002490');
        $file = $this->file('pdf');
        $po = new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => 'Nobody We Know',
                'line_items' => [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]],
            ],
        );
        $waiting = $this->ingest(
            'pdf',
            $po,
            from: 'someone@nowhere.test',
            file: $file
        );

        $dismissed = $this->dismissTool()->__invoke($waiting->getKey(), 'They will send a corrected PO');

        $this->assertTrue($dismissed['success'], json_encode($dismissed));
        $waiting->refresh();
        $this->assertSame(PdfIngestStatusEnum::DISMISSED, $waiting->status);
        $this->assertSame('Dismissed: They will send a corrected PO', $waiting->rejected_reason);
        $this->assertStringContainsString('Nobody We Know', $waiting->inbound_metadata['dismissed']['waited_for']);
        $this->assertSame($this->user->getId(), $waiting->inbound_metadata['dismissed']['users_id']);
        $this->assertSame([], $this->waitingIds());
        $this->assertFalse($this->dismissTool()->__invoke($waiting->getKey(), 'Twice')['success']);

        $sentAgain = $this->ingest(
            'pdf',
            $po,
            from: 'someone@nowhere.test',
            file: $file
        );

        $this->assertSame(PdfIngestStatusEnum::NEEDS_REVIEW, $sentAgain->status, 'A dismissed row is not a duplicate.');
        $this->assertSame([$sentAgain->getKey()], $this->waitingIds());
    }

    public function testTheScreenDismissesAWaitingPoAndListsTheInboxHistory(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $made = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => $this->customer->name,
                'po_number' => '4200',
                'line_items' => [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]],
            ],
        ));
        $waiting = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => 'Nobody We Know',
                'line_items' => [['description' => 'Something', 'qty' => 1]],
            ],
        ), from: 'someone@nowhere.test');
        $onTheAccountingInbox = $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: ['customer_name' => $this->customer->name],
        ), customerPoInbox: false);
        $seller = ['X-Kanvas-Location' => $this->seller->defaultBranch->uuid];

        $dismissed = $this->graphQL(
            'mutation ($id: ID!) {
                dismissScribeCustomerPoWaiting(id: $id, reason: "Spam") { id status rejected_reason }
            }',
            ['id' => $waiting->getKey()],
            headers: $seller
        )->json('data.dismissScribeCustomerPoWaiting');

        $this->assertSame('DISMISSED', $dismissed['status']);
        $this->assertSame('Dismissed: Spam', $dismissed['rejected_reason']);

        $history = $this->graphQL(
            '{ scribeCustomerPoInboxHistory(orderBy: [{ column: ID, order: ASC }]) {
                data { id inbox status rejected_reason sales_order { order_number document_status } }
            } }',
            headers: $seller
        )->json('data.scribeCustomerPoInboxHistory.data');

        $this->assertSame(
            [(string) $made->getKey(), (string) $waiting->getKey()],
            array_column($history, 'id'),
            'A document that came in on the accounting inbox is not part of the PO inbox history.'
        );
        $this->assertNotContains((string) $onTheAccountingInbox->getKey(), array_column($history, 'id'));
        $this->assertSame(['CUSTOMER_PO', 'CUSTOMER_PO'], array_column($history, 'inbox'));
        $this->assertSame(['ENTITY_CREATED', 'DISMISSED'], array_column($history, 'status'));
        $this->assertSame(
            SalesOrder::query()->whereKey($made->linked_entity_id)->value('order_number'),
            $history[0]['sales_order']['order_number']
        );
        $this->assertNull($history[1]['sales_order']);
    }

    /**
     * The reason on the row is mailed to the owner and shown on the screen: an exception's own words (a database
     * error and its SQL, a file URL, a provider's message) never go in it.
     */
    public function testAFailureOnOurSideNeverShowsItsOwnWordsToAPerson(): void
    {
        $log = $this->ingest('csv', null);

        $this->assertSame(PdfIngestStatusEnum::FAILED, $log->status);
        $this->assertStringContainsString('error on our side', (string) $log->rejected_reason);
        $this->assertStringNotContainsString('example.test', (string) $log->rejected_reason);
        $this->assertStringNotContainsString('SQLSTATE', (string) $log->rejected_reason);
    }

    public function testAWaitingPoIsListedAndLeavesTheListOnceItsClientIsNamed(): void
    {
        $black = $this->variant('4511338002490');
        $file = $this->file('pdf');
        $extracted = ['line_items' => [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]]];
        $log = $this->ingest(
            'pdf',
            new PdfClassificationResult(
                document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
                confidence: 0.95,
                extracted: $extracted,
            ),
            from: 'Rep <rep@elsewhere.test>',
            file: $file
        );
        $this->ingest('pdf', new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::VENDOR_INVOICE,
            confidence: 0.95,
            extracted: ['vendor_name' => 'Some Supplier', 'total' => 100],
        ));

        $this->assertSame([$log->getKey()], $this->waitingIds(), 'A refused invoice is not a PO waiting for a person.');
        $this->assertStringContainsString('no name on the PO', (string) $log->rejected_reason);

        $listed = $this->waitingTool()->__invoke();
        $this->assertTrue($listed['success']);
        $this->assertSame(1, $listed['count']);
        $this->assertSame($file->getKey(), $listed['waiting'][0]['filesystem_id']);
        $this->assertSame('Rep <rep@elsewhere.test>', $listed['waiting'][0]['sender_email']);
        $this->assertStringContainsString('Which client is it?', $listed['waiting'][0]['waiting_for']);

        $onScreen = $this->graphQL(
            '{ scribeCustomerPosWaiting { data { id rejected_reason filesystem { id } } } }',
            headers: ['X-Kanvas-Location' => $this->seller->defaultBranch->uuid]
        )->json('data.scribeCustomerPosWaiting.data');
        $this->assertSame([(string) $log->getKey()], array_column($onScreen, 'id'));

        $result = $this->nameTheClient($file, $extracted, 'hashed-by-the-agent-' . uniqid());

        $this->assertSame(CustomerPoIntakeResult::CREATED, $result->outcome, implode(' ', $result->problems));
        $log->refresh();
        $this->assertSame(PdfIngestStatusEnum::ENTITY_CREATED, $log->status);
        $this->assertSame(RouteCustomerPoAction::LINKED_ENTITY_TYPE, $log->linked_entity_type);
        $this->assertSame($result->salesOrder->getId(), (int) $log->linked_entity_id);
        $this->assertNull($log->rejected_reason);
        $this->assertStringContainsString('Which client is it?', $log->inbound_metadata['settled']['waited_for']);
        $this->assertSame($this->user->getId(), $log->inbound_metadata['settled']['users_id']);
        $this->assertSame([], $this->waitingIds());
        $this->assertSame(ToolOutcomeEnum::NOOP->value, $this->waitingTool()->__invoke()['outcome']);
    }

    public function testAnotherCompanysWaitingPoIsNeverListedOrSettled(): void
    {
        $file = $this->file('pdf');
        $theirs = $this->ingest(
            'pdf',
            new PdfClassificationResult(
                document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
                confidence: 0.95,
                extracted: ['line_items' => [['description' => 'Something', 'qty' => 1, 'unit_price' => 1.0]]],
            ),
            from: 'rep@elsewhere.test',
            file: $file
        );
        $theirs->companies_id = $this->clientCompany->getId();
        $theirs->saveOrFail();

        $this->assertSame(ToolOutcomeEnum::NOOP->value, $this->waitingTool()->__invoke()['outcome']);

        $black = $this->variant('4511338002490');
        $this->nameTheClient(
            $file,
            ['line_items' => [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]]],
            (string) $theirs->content_sha256
        );

        $this->assertSame(PdfIngestStatusEnum::NEEDS_REVIEW, $theirs->refresh()->status);
        $this->assertNull($theirs->linked_entity_id);
    }

    /**
     * What the agent does once a person says which client a waiting PO is from: the same file, read for them.
     *
     * @param array<string, mixed> $extracted
     */
    private function nameTheClient(Filesystem $file, array $extracted, string $contentHash): CustomerPoIntakeResult
    {
        return new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'chat',
            file: $file,
            client: $this->customer,
            extracted: $extracted,
            contentHash: $contentHash,
        ))->execute();
    }

    private function assertOwnerToldItNeedsReview(): void
    {
        Notification::assertSentTo(
            $this->user,
            CustomerPoIntakeNotification::class,
            fn (CustomerPoIntakeNotification $mail): bool => $mail->getData()['kind']
                === CustomerPoIntakeNotification::NEEDS_REVIEW
                && $mail->channels() === ['mail', 'database']
        );
    }

    /**
     * @return list<int>
     */
    private function waitingIds(): array
    {
        return PdfIngestLog::query()
            ->where('companies_id', $this->seller->getId())
            ->waitingCustomerPo()
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function dismissTool(): DismissWaitingCustomerPoTool
    {
        return new DismissWaitingCustomerPoTool()->withContext($this->kanvasApp, $this->seller, $this->user);
    }

    private function waitingTool(): ListWaitingCustomerPosTool
    {
        return new ListWaitingCustomerPosTool()->withContext($this->kanvasApp, $this->seller, $this->user);
    }

    /**
     * A spreadsheet never reaches the classifier: an empty fake throws if it is asked.
     */
    public function testAFileWithTwoPosMakesASalesOrderForEach(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $file = $this->file('pdf');
        $po = $this->twoPos($black->barcode);

        $log = $this->ingest('pdf', $po, file: $file);

        $this->assertSame(PdfIngestStatusEnum::ENTITY_CREATED, $log->status, (string) $log->rejected_reason);
        $this->assertSame(['5100', '5101'], $this->standingPoNumbers());
        Notification::assertSentToTimes($this->user, CustomerPoIntakeNotification::class, 2);

        $sentAgain = $this->ingest('pdf', $po, file: $file);

        $this->assertSame(PdfIngestStatusEnum::IGNORED_DUPLICATE, $sentAgain->status);
        $this->assertSame(['5100', '5101'], $this->standingPoNumbers());
        $this->assertSame(
            [CustomerPoIntakeResult::DUPLICATE],
            array_column($sentAgain->inbound_metadata['other_sales_orders'], 'outcome')
        );
        Notification::assertSentToTimes($this->user, CustomerPoIntakeNotification::class, 4);

        $second = SalesOrder::query()
            ->where('companies_id', $this->seller->getId())
            ->where('customer_po_number', '5101')
            ->firstOrFail();
        new CancelSalesOrderAction($second, 'The quantities were wrong')->execute();
        $afterCancel = $this->ingest('pdf', $po, file: $file);

        $this->assertSame(
            PdfIngestStatusEnum::ENTITY_CREATED,
            $afterCancel->status,
            (string) $afterCancel->rejected_reason
        );
        $this->assertSame(['5100', '5101'], $this->standingPoNumbers());
    }

    public function testEachUnregisteredPoHasItsOwnReviewNotification(): void
    {
        $data = $this->twoPos('4511338002490', 'Nobody Known')->extracted;
        $data['customer_name'] = 'Another Unknown Buyer';
        $po = new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: $data,
        );
        $log = $this->ingest('pdf', $po, from: 'Rep <rep@unknown.test>');

        $entries = $log->inbound_metadata['other_sales_orders'];
        $this->assertSame(['5100', '5101'], array_column($entries, 'po_number'));
        Notification::assertSentToTimes($this->user, CustomerPoIntakeNotification::class, 2);
        foreach ($entries as $entry) {
            $this->assertSame(CustomerPoIntakeResult::NEEDS_ATTENTION, $entry['outcome']);
            $this->assertNotEmpty($entry['problems']);
            Notification::assertSentTo(
                $this->user,
                CustomerPoIntakeNotification::class,
                fn (CustomerPoIntakeNotification $mail): bool => in_array(
                    "PO {$entry['po_number']}",
                    $mail->getData()['details'],
                    true
                )
            );
        }
    }

    public function testAFurtherPoWithAnUnknownClientKeepsTheFileWaiting(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);

        $file = $this->file('pdf');
        $po = $this->twoPos($black->barcode, 'Nobody Known');

        // An unknown sender, so each PO is told apart by the name printed on it.
        $log = $this->ingest('pdf', $po, from: 'Rep <rep@unknown.test>', file: $file);

        $this->assertSame(PdfIngestStatusEnum::NEEDS_REVIEW, $log->status);
        $this->assertNull($log->linked_entity_id);
        $this->assertSame(['5100'], $this->standingPoNumbers());
        $this->assertStringContainsString('Nobody Known', (string) $log->rejected_reason);
        $this->assertStringContainsString('Already a sales order: ', (string) $log->rejected_reason);
        $this->assertContains($log->id, $this->waitingIds());

        $other = Organization::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->seller->getId(),
            'users_id' => $this->user->getId(),
            'name' => 'Branch ' . uniqid(),
        ]);
        $named = new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'chat',
            file: $file,
            client: $other,
            extracted: $po->extracted,
            contentHash: (string) $log->content_sha256,
        ))->execute();

        $this->assertSame(
            [CustomerPoIntakeResult::DUPLICATE, CustomerPoIntakeResult::CREATED],
            array_column($named->all(), 'outcome'),
            'The client named for the waiting PO never registers the first one again.'
        );
        $log->refresh();
        $this->assertEquals($named->salesOrder->getId(), $log->linked_entity_id);
        $this->assertEquals([[
            'sales_order_id' => $named->others[0]->salesOrder->getId(),
            'outcome' => CustomerPoIntakeResult::CREATED,
        ]], $log->inbound_metadata['other_sales_orders']);
        $this->assertSame(['5100', '5101'], $this->standingPoNumbers());
    }

    public function testTheFirstPoFailingDoesNotStopTheSecond(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $po = $this->twoPos($black->barcode);
        $extracted = $po->extracted;
        $extracted['line_items'] = [['description' => 'NOT IN THE CATALOG', 'qty' => 1, 'unit_price' => -1]];

        $result = $this->receive($extracted, $this->file('pdf'));

        $this->assertSame(
            [CustomerPoIntakeResult::NEEDS_ATTENTION, CustomerPoIntakeResult::CREATED],
            array_column($result->all(), 'outcome')
        );
        $this->assertInstanceOf(ValidationException::class, $result->error);
        $this->assertSame(['5101'], $this->standingPoNumbers());
    }

    public function testANamedClientOfAFileOfTwoCustomersIsOnlyTheNamedPos(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $po = $this->twoPos($black->barcode, 'Nobody Known');
        $extracted = [...$po->extracted, 'customer_name' => 'Somebody Unknown'];
        $file = $this->file('pdf');

        $unnamed = $this->receive($extracted, $file, $this->customer);

        $this->assertSame([], $this->standingPoNumbers(), 'One client is never guessed for two customers.');
        $this->assertStringContainsString('name the PO number', implode(' ', $unnamed->problems));

        $this->receive(
            $extracted,
            $file,
            $this->customer,
            '5101'
        );

        $this->assertSame(['5101'], $this->standingPoNumbers());
    }

    public function testANumberTwoCustomersShareNamesNeitherPo(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $lines = [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]];
        $extracted = [
            'customer_name' => 'Somebody Unknown',
            'po_number' => '5100',
            'line_items' => $lines,
            'other_purchase_orders' => [
                ['po_number' => '5100', 'customer_name' => 'Nobody Known', 'line_items' => $lines],
            ],
        ];

        $result = $this->receive(
            $extracted,
            $this->file('pdf'),
            $this->customer,
            '5100'
        );

        $this->assertSame([], $this->standingPoNumbers());
        $this->assertSame(
            [CustomerPoIntakeResult::NEEDS_ATTENTION, CustomerPoIntakeResult::NEEDS_ATTENTION],
            array_column($result->all(), 'outcome')
        );
    }

    public function testPosWithNoNumberAreToldApartWhateverOrderTheyAreReadIn(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $known = ['customer_name' => $this->customer->name, 'line_items' => [['upc' => $black->barcode, 'qty' => 3]]];
        $unknown = ['customer_name' => 'Nobody Known', 'line_items' => [['upc' => $black->barcode, 'qty' => 9]]];
        $file = $this->file('pdf');

        $this->receive([...$known, 'other_purchase_orders' => [$unknown]], $file);
        $again = $this->receive([...$unknown, 'other_purchase_orders' => [$known]], $file);

        $this->assertSame(
            [CustomerPoIntakeResult::NEEDS_ATTENTION, CustomerPoIntakeResult::DUPLICATE],
            array_column($again->all(), 'outcome')
        );
        $this->assertSame(1, SalesOrder::query()->where('companies_id', $this->seller->getId())->count());
    }

    public function testAClientNamedForAPoTheFileDoesNotHoldGoesToNoPo(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);

        $result = $this->receive(
            $this->twoPos($black->barcode)->extracted,
            $this->file('pdf'),
            $this->customer,
            '999'
        );

        $this->assertSame(CustomerPoIntakeResult::NEEDS_ATTENTION, $result->outcome);
        $this->assertStringContainsString('no PO 999', implode(' ', $result->problems));
        $this->assertSame([], $this->standingPoNumbers());
    }

    public function testOnePoRegisteredTwiceDoesNotCountAsTwoPosOfTheFile(): void
    {
        $black = $this->variant('4511338002490');
        $this->clientPrices([$black->barcode => 2.90]);
        $lines = [['upc' => $black->barcode, 'qty' => 3, 'unit_price' => 2.90]];
        $hash = hash('sha256', uniqid());

        foreach (['5100', '5101'] as $number) {
            $made = $this->receive(['po_number' => $number, 'line_items' => $lines], $this->file('pdf'), $this->customer);
            $made->salesOrder->set(ReceiveCustomerPoAction::CONTENT_HASH_FIELD, $hash);
            $made->salesOrder->set(ReceiveCustomerPoAction::INTAKE_FIELD, ['orders_in_file' => 2, 'po_in_file' => 'same']);
        }

        $this->assertTrue(ReceiveCustomerPoAction::lacksOrders($this->seller, $hash));
    }

    /**
     * @param array<string, mixed> $extracted
     */
    private function receive(
        array $extracted,
        Filesystem $file,
        ?Organization $client = null,
        ?string $clientPoNumber = null
    ): CustomerPoIntakeResult {
        return new ReceiveCustomerPoAction(new CustomerPoSubmission(
            app: $this->kanvasApp,
            seller: $this->seller,
            submittedBy: $this->user,
            source: 'chat',
            file: $file,
            client: $client,
            extracted: $extracted,
            contentHash: hash('sha256', $file->name),
            clientPoNumber: $clientPoNumber,
        ))->execute();
    }

    private function twoPos(string $barcode, ?string $secondCustomer = null): PdfClassificationResult
    {
        $lines = [['upc' => $barcode, 'qty' => 3, 'unit_price' => 2.90]];

        return new PdfClassificationResult(
            document_type: PdfIngestDocumentTypeEnum::CUSTOMER_PO,
            confidence: 0.95,
            extracted: [
                'customer_name' => $this->customer->name,
                'po_number' => '5100',
                'line_items' => $lines,
                'other_purchase_orders' => [
                    ['po_number' => '5101', 'customer_name' => $secondCustomer, 'line_items' => $lines],
                ],
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function standingPoNumbers(): array
    {
        return SalesOrder::query()
            ->where('companies_id', $this->seller->getId())
            ->standing()
            ->whereIn('customer_po_number', ['5100', '5101'])
            ->orderBy('customer_po_number')
            ->pluck('customer_po_number')
            ->all();
    }

    private function ingest(
        string $fileType,
        ?PdfClassificationResult $classified,
        ?string $from = null,
        ?Filesystem $file = null,
        ?Throwable $failure = null,
        bool $customerPoInbox = true,
        ?string $messageId = null,
        bool $isRetry = false
    ): PdfIngestLog {
        $classifier = new FakePdfClassifier();

        if ($classified !== null) {
            $classifier->queue($classified);
        }

        if ($failure !== null) {
            $classifier->queueException($failure);
        }

        return new ProcessAccountingPdfAction(
            input: new PdfIngestInput(
                app: $this->kanvasApp,
                company: $this->seller,
                pdf: $file ?? $this->file($fileType),
                messageId: $messageId ?? 'po-inbox-' . uniqid(),
                fromEmail: $from ?? 'Buyer <' . $this->clientCompany->email . '>',
                customerPoInbox: $customerPoInbox,
                notifyUser: $this->user,
            ),
            user: $this->user,
            classifier: $classifier,
            hasher: new FakePdfContentHasher(),
            isRetry: $isRetry,
        )->execute();
    }

    private function pendingRow(Filesystem $file, string $messageId): PdfIngestLog
    {
        $log = $this->ingest(
            'pdf',
            null,
            file: $file,
            failure: new RuntimeException('Gone.'),
            messageId: $messageId
        );
        $log->status = PdfIngestStatusEnum::PENDING;
        $log->document_type = PdfIngestDocumentTypeEnum::UNKNOWN;
        $log->saveOrFail();

        return $log;
    }

    private function file(string $fileType): Filesystem
    {
        $file = new Filesystem();
        $file->apps_id = $this->kanvasApp->getId();
        $file->companies_id = $this->seller->getId();
        $file->users_id = $this->user->getId();
        $file->name = 'po-' . uniqid() . '.' . $fileType;
        $file->path = 'inbound/' . $file->name;
        $file->url = 'https://example.test/' . $file->path;
        $file->size = '1234';
        $file->file_type = $fileType;
        $file->saveOrFail();

        return $file;
    }
}
