<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use Tests\Scribe\ScribeTestCase;

/**
 * A screen sends a line's tax rate and the API works the amount out. An amount that is sent is kept as it is,
 * which is what a document issued in another system needs.
 */
class LineTaxFromRateGraphQLTest extends ScribeTestCase
{
    private const string LINES = 'tax_native total_native lines { description tax_rate tax_amount_native }';

    public function test_an_invoice_line_with_a_rate_and_no_amount_gets_its_tax(): void
    {
        $invoice = $this->create('createScribeInvoice', 'ScribeInvoiceInput', [
            [
                'description' => 'Taxed, after its discount',
                'quantity' => 2,
                'unit_price_native' => 500,
                'discount_amount_native' => 100,
                'tax_rate' => 18,
            ],
            [
                'description' => 'Rate as a fraction',
                'unit_price_native' => 200,
                'tax_rate' => 0.16,
            ],
            [
                'description' => 'Exempt',
                'unit_price_native' => 50,
                'tax_rate' => 0,
            ],
            [
                'description' => 'No tax said',
                'unit_price_native' => 10,
            ],
        ]);

        $this->assertSame(
            [162.0, 32.0, 0.0, 0.0],
            array_map(static fn (array $line): float => (float) $line['tax_amount_native'], $invoice['lines'])
        );
        $this->assertEqualsWithDelta(194.0, (float) $invoice['tax_native'], 0.001);
        $this->assertEqualsWithDelta(1354.0, (float) $invoice['total_native'], 0.001);
    }

    public function test_an_amount_that_was_sent_is_kept_whatever_the_rate_says(): void
    {
        $invoice = $this->create('createScribeInvoice', 'ScribeInvoiceInput', [
            [
                'description' => 'Charged elsewhere',
                'unit_price_native' => 1000,
                'tax_rate' => 18,
                'tax_amount_native' => 179.99,
            ],
            [
                'description' => 'Zero on purpose',
                'unit_price_native' => 1000,
                'tax_rate' => 18,
                'tax_amount_native' => 0,
            ],
        ]);

        $this->assertSame(
            [179.99, 0.0],
            array_map(static fn (array $line): float => (float) $line['tax_amount_native'], $invoice['lines'])
        );
    }

    public function test_a_quote_line_with_a_rate_and_no_amount_gets_its_tax(): void
    {
        $quote = $this->create('createScribeQuote', 'ScribeQuoteInput', [
            [
                'description' => 'Consulting',
                'quantity' => 3,
                'unit_price_native' => 33.33,
                'tax_rate' => 18,
            ],
        ]);

        $this->assertEqualsWithDelta(18.0, (float) $quote['lines'][0]['tax_amount_native'], 0.001);
        $this->assertEqualsWithDelta(117.99, (float) $quote['total_native'], 0.001);
    }

    public function test_a_rate_that_is_not_a_percentage_is_refused(): void
    {
        $response = $this->graphQL($this->mutation('createScribeInvoice', 'ScribeInvoiceInput'), [
            'input' => [
                'customer_organization_id' => $this->seedTestOrganization('Tax Customer')->getId(),
                'currency' => 'USD',
                'lines' => [['description' => 'Bad rate', 'unit_price_native' => 10, 'tax_rate' => 180]],
            ],
        ]);

        $this->assertStringContainsString('between 0 and 100', (string) $response->json('errors.0.message'));
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return array<string, mixed>
     */
    private function create(string $mutation, string $inputType, array $lines): array
    {
        return $this->graphQL($this->mutation($mutation, $inputType), [
            'input' => [
                'customer_organization_id' => $this->seedTestOrganization('Tax Customer')->getId(),
                'currency' => 'USD',
                'lines' => $lines,
            ],
        ])->assertSuccessful()->json("data.{$mutation}");
    }

    private function mutation(string $mutation, string $inputType): string
    {
        return "mutation (\$input: {$inputType}!) { {$mutation}(input: \$input) { " . self::LINES . ' } }';
    }
}
