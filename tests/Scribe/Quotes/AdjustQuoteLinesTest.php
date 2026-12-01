<?php

declare(strict_types=1);

namespace Tests\Scribe\Quotes;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Scribe\Quotes\Actions\AcceptQuoteAction;
use Kanvas\Scribe\Quotes\Actions\CreateQuoteAction;
use Kanvas\Scribe\Quotes\Actions\SendQuoteAction;
use Kanvas\Scribe\Quotes\DataTransferObject\Quote as QuoteData;
use Kanvas\Scribe\Quotes\DataTransferObject\QuoteLine as QuoteLineData;
use Kanvas\Scribe\Quotes\Enums\QuoteStatusEnum;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\Quotes\Services\QuoteStatusTotalsService;
use PHPUnit\Framework\Attributes\Group;
use Spatie\LaravelData\DataCollection;
use Tests\Scribe\SalesOrders\Intake\Concerns\BuildsCustomerPoTenant;
use Tests\TestCase;

/**
 * A quote not yet accepted is changed line by line from the screen, and every change is a revision: the quote
 * the customer holds is superseded, never rewritten. Serial: the tenant's pricing switch is an app setting.
 */
#[Group('serial')]
class AdjustQuoteLinesTest extends TestCase
{
    use BuildsCustomerPoTenant;
    use DatabaseTransactions;

    protected array $connectionsToTransact = [
        'mysql',
        'ecosystem',
        'inventory',
        'commerce',
        'crm',
        'social',
        'accounting',
    ];

    private const string ADJUST = '
        mutation ($id: ID!, $operations: [ScribeDocumentLineChangeInput!]!, $reason: String) {
            adjustScribeQuoteLines(id: $id, operations: $operations, reason: $reason) {
                id
                status
                parent_quote { id status }
                subtotal_native
                tax_native
                total_native
                metadata
                lines { description quantity unit_price_native tax_amount_native }
            }
        }';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCustomerPoTenant();
    }

    protected function tearDown(): void
    {
        $this->tearDownCustomerPoTenant();
        parent::tearDown();
    }

    public function testChangesToASentQuoteBecomeItsNextRevision(): void
    {
        $black = $this->variant('4511338002490');
        $red = $this->variant('4511338002506');
        $this->clientPrices([$red->barcode => 3.10]);
        $quote = $this->sentQuote($black);
        [$goods, $training] = $quote->lines->all();

        $revision = $this->adjust($quote, [
            ['op' => 'UPDATE', 'line_id' => $goods->id, 'quantity' => 12],
            ['op' => 'REMOVE', 'line_id' => $training->id],
            ['op' => 'ADD', 'variant_id' => $red->getId(), 'quantity' => 2],
            ['op' => 'ADD', 'description' => 'Delivery', 'unit_price' => 40],
        ], 'Customer asked for more')->assertSuccessful()->json('data.adjustScribeQuoteLines');

        $this->assertNotSame((string) $quote->getId(), $revision['id'], 'The sent quote is not rewritten.');
        $this->assertSame('DRAFT', $revision['status'], 'A revision is sent again.');
        $this->assertSame(
            ['id' => (string) $quote->getId(), 'status' => 'SUPERSEDED'],
            $revision['parent_quote']
        );
        $this->assertSame(
            [[12, 2.90, 6.26], [2, 3.10, 0.0], [1, 40.0, 0.0]],
            array_map(
                static fn (array $line): array => [
                    $line['quantity'],
                    (float) $line['unit_price_native'],
                    (float) $line['tax_amount_native'],
                ],
                $revision['lines']
            ),
            'The tax follows the quantity, the product takes the client\'s price, the fee the price given.'
        );
        $this->assertEqualsWithDelta(81.0, (float) $revision['subtotal_native'], 0.001);
        $this->assertEqualsWithDelta(87.26, (float) $revision['total_native'], 0.001);
        $this->assertSame(
            ['update', 'remove', 'add', 'add'],
            array_column($revision['metadata']['line_changes'], 'op')
        );
        $this->assertSame('Customer asked for more', $revision['metadata']['line_changes'][0]['reason']);
    }

    public function testAChangeThatCannotBeMadeLeavesTheQuoteAsItWas(): void
    {
        $black = $this->variant('4511338002490');
        $quote = $this->sentQuote($black);
        [$goods, $training] = $quote->lines->all();
        $refused = [
            'Line 999999 is not on this quote.' => [['op' => 'UPDATE', 'line_id' => 999999, 'quantity' => 1]],
            'A quantity has to be more than zero.' => [['op' => 'UPDATE', 'line_id' => $goods->id, 'quantity' => 0]],
            'Say the new quantity, price or tax rate of the line.' => [['op' => 'UPDATE', 'line_id' => $goods->id]],
            "{$black->sku} is already on the quote: change its quantity instead." => [
                ['op' => 'ADD', 'variant_id' => $black->getId(), 'quantity' => 1],
            ],
            'Say which product to add, or describe the line and give its price.' => [
                ['op' => 'ADD', 'description' => 'Delivery'],
            ],
            'A quote needs at least one line: reject it instead.' => [
                ['op' => 'REMOVE', 'line_id' => $goods->id],
                ['op' => 'REMOVE', 'line_id' => $training->id],
            ],
        ];

        foreach ($refused as $message => $operations) {
            $this->adjust($quote, $operations)->assertGraphQLErrorMessage($message);
        }

        new AcceptQuoteAction($quote, $this->user)->execute();
        $accepted = $this->adjust($quote, [['op' => 'UPDATE', 'line_id' => $goods->id, 'quantity' => 2]]);

        $this->assertNotEmpty($accepted->json('errors'), 'An accepted quote is what the customer agreed to.');
        $this->assertSame(QuoteStatusEnum::ACCEPTED, $quote->fresh()->status);
        $this->assertSame(0, Quote::query()->where('parent_quote_id', $quote->getId())->count());
    }

    public function testTheTabsCountTheSellersQuotesOnlyAndOneQuoteIsFoundByItsId(): void
    {
        $black = $this->variant('4511338002490');
        $sent = $this->sentQuote($black);
        $this->sentQuote($black);
        $another = new CreateQuoteAction(
            data: new QuoteData(
                app: $this->kanvasApp,
                company: $this->clientCompany,
                billable: null,
                lines: new DataCollection(QuoteLineData::class, [
                    new QuoteLineData(description: 'Theirs', quantity: 1, unit_price_native: 999.0),
                ]),
                currency: 'USD',
                fx_rate_to_base: 1.0,
            ),
            user: $this->user,
        )->execute();
        $asSeller = ['X-Kanvas-Location' => $this->seller->defaultBranch->uuid];

        $this->graphQL('{ scribeQuoteStatusTotals { status currency count total } }', headers: $asSeller)
            ->assertJsonPath('data.scribeQuoteStatusTotals', [
                ['status' => 'SENT', 'currency' => 'USD', 'count' => 2, 'total' => '141.06'],
            ]);
        $this->assertSame(
            [['status' => 'draft', 'currency' => 'USD', 'count' => 1, 'total' => '999.0000']],
            new QuoteStatusTotalsService()->summarize($this->kanvasApp, $this->clientCompany),
            'Another company\'s quote is counted for that company only.'
        );
        $this->assertSame($this->clientCompany->getId(), (int) $another->companies_id);

        $this->graphQL('
            query ($id: Mixed) {
                scribeQuotes(where: { column: ID, value: $id }) { data { id quote_number } }
            }', ['id' => $sent->getId()], headers: $asSeller)
            ->assertJsonPath('data.scribeQuotes.data', [
                ['id' => (string) $sent->getId(), 'quote_number' => $sent->quote_number],
            ]);
    }

    public function testOnlyADraftsNotesAreSetAndOnlyTheOnesSent(): void
    {
        $sent = $this->sentQuote($this->variant('4511338002490'));
        $draft = $this->adjust($sent, [['op' => 'UPDATE', 'line_id' => $sent->lines->first()->id, 'quantity' => 7]])
            ->assertSuccessful()
            ->json('data.adjustScribeQuoteLines');
        $setNotes = '
            mutation ($id: ID!, $notes: String) {
                updateScribeQuoteNotes(id: $id, notes: $notes) { notes internal_notes }
            }';
        $asSeller = ['X-Kanvas-Location' => $this->seller->defaultBranch->uuid];
        Quote::query()->whereKey($draft['id'])->update(['internal_notes' => 'Margin is thin']);

        $this->graphQL($setNotes, ['id' => $draft['id'], 'notes' => '  Delivery in two weeks  '], headers: $asSeller)
            ->assertJsonPath('data.updateScribeQuoteNotes', [
                'notes' => 'Delivery in two weeks',
                'internal_notes' => 'Margin is thin',
            ]);
        $this->graphQL($setNotes, ['id' => $draft['id'], 'notes' => ''], headers: $asSeller)
            ->assertJsonPath('data.updateScribeQuoteNotes.notes', null);

        $onSent = $this->graphQL($setNotes, ['id' => $sent->getId(), 'notes' => 'Changed'], headers: $asSeller);

        $this->assertStringContainsString("only a draft's notes", (string) $onSent->json('errors.0.message'));
        $this->assertNull($sent->fresh()->notes);
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function adjust(Quote $quote, array $operations, ?string $reason = null): TestResponse
    {
        return $this->graphQL(
            self::ADJUST,
            ['id' => $quote->getId(), 'operations' => $operations, 'reason' => $reason],
            headers: ['X-Kanvas-Location' => $this->seller->defaultBranch->uuid]
        );
    }

    private function sentQuote(Variants $variant): Quote
    {
        $draft = new CreateQuoteAction(
            data: new QuoteData(
                app: $this->kanvasApp,
                company: $this->seller,
                billable: $this->customer,
                lines: new DataCollection(QuoteLineData::class, [
                    new QuoteLineData(
                        description: (string) $variant->name,
                        quantity: 6,
                        unit_price_native: 2.90,
                        sku: $variant->sku,
                        tax_rate: 0.18,
                        tax_amount_native: 3.13,
                        metadata: ['variant_id' => $variant->getId()],
                    ),
                    new QuoteLineData(description: 'Training', quantity: 1, unit_price_native: 50.0),
                ]),
                currency: 'USD',
                fx_rate_to_base: 1.0,
            ),
            user: $this->user,
        )->execute();

        return new SendQuoteAction(quote: $draft, billable: $this->customer, user: $this->user)->execute();
    }
}
