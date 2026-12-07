<?php

declare(strict_types=1);

namespace Tests\Scribe\Invoices;

use Illuminate\Support\Carbon;
use Kanvas\Connectors\Acumatica\Enums\CustomFieldEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Neuron\Tools\Accounting\CreateArInvoiceTool;
use Kanvas\Scribe\FxRates\Models\FxRate;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Tests\Scribe\ScribeTestCase;

/**
 * The test ledger keeps its books in USD, so a CHF invoice needs the published CHF/USD rate.
 */
class InvoiceLedgerRateTest extends ScribeTestCase
{
    public function test_an_invoice_in_another_currency_is_booked_at_the_published_rate(): void
    {
        $this->forgetFrancRates();
        $this->publishFrancRate(2.0);

        $invoice = $this->createInvoice(['currency' => 'CHF']);

        $this->assertSame(2.0, (float) $invoice->fx_rate_to_base);
        $this->assertSame(100.0, (float) $invoice->total_native);
        $this->assertSame(200.0, (float) $invoice->total_base);
    }

    public function test_an_invoice_is_not_booked_at_parity_when_no_rate_is_published(): void
    {
        $this->forgetFrancRates();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('No CHF/USD exchange rate is published');

        $this->createInvoice(['currency' => 'CHF']);
    }

    public function test_a_stated_rate_wins_over_the_published_one(): void
    {
        $this->forgetFrancRates();
        $this->publishFrancRate(2.0);

        $invoice = $this->createInvoice(['currency' => 'CHF', 'fx_rate_to_base' => 1.5]);

        $this->assertSame(1.5, (float) $invoice->fx_rate_to_base);
        $this->assertSame(150.0, (float) $invoice->total_base);
    }

    public function test_an_invoice_in_the_ledger_currency_needs_no_rate(): void
    {
        $invoice = $this->createInvoice(['currency' => 'USD']);

        $this->assertSame(1.0, (float) $invoice->fx_rate_to_base);
        $this->assertSame(100.0, (float) $invoice->total_base);
    }

    public function test_the_agent_books_its_invoice_at_the_published_rate_and_refuses_without_one(): void
    {
        $this->forgetFrancRates();
        $customer = $this->seedTestOrganization('Franc Invoice Customer');
        $customer->set(CustomFieldEnum::CUSTOMER_ID->value, 'C0000777');
        $tool = new CreateArInvoiceTool()->withContext($this->kanvasApp, $this->company, static::$cachedUser);

        $refused = $tool->__invoke(
            customer_name: 'Franc Invoice Customer',
            memo: 'franc work',
            amount: 100.0,
            currency: 'CHF'
        );

        $this->assertFalse($refused['created']);
        $this->assertSame('no_exchange_rate', $refused['reason']);

        $this->publishFrancRate(2.0);
        $created = $tool->__invoke(
            customer_name: 'Franc Invoice Customer',
            memo: 'franc work',
            amount: 100.0,
            currency: 'CHF'
        );

        $this->assertTrue($created['created']);
        $invoice = Invoice::getById($created['invoice_id']);
        $this->assertSame(2.0, (float) $invoice->fx_rate_to_base);
        $this->assertSame(200.0, (float) $invoice->total_base);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function createInvoice(array $input): Invoice
    {
        return new CreateInvoiceAction(
            InvoiceData::from($this->kanvasApp, $this->company, [
                'customer_organization_id' => $this->seedTestOrganization('Ledger Rate Customer')->getId(),
                'lines' => [['description' => 'Consulting', 'quantity' => 1, 'unit_price_native' => 100]],
                ...$input,
            ]),
            static::$cachedUser
        )->execute();
    }

    private function publishFrancRate(float $rate): void
    {
        FxRate::query()->create([
            'apps_id' => $this->kanvasApp->getId(),
            'base_currency' => 'CHF',
            'quote_currency' => 'USD',
            'rate' => $rate,
            'rate_date' => Carbon::today(),
            'source' => 'test',
        ]);
    }

    private function forgetFrancRates(): void
    {
        FxRate::query()
            ->whereIn('base_currency', ['CHF', 'USD'])
            ->whereIn('quote_currency', ['CHF', 'USD'])
            ->delete();
    }
}
