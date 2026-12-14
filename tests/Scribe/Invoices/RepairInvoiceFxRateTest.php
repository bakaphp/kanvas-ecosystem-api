<?php

declare(strict_types=1);

namespace Tests\Scribe\Invoices;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\FxRates\Models\FxRate;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\IssueInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\RepairInvoiceFxRateAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceFxRepair;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Invoices\Services\MisbookedInvoiceFxRateService;
use Kanvas\Scribe\Ledger\Enums\JournalEntryStatusEnum;
use Kanvas\Scribe\Ledger\Models\JournalEntry;
use Spatie\LaravelData\DataCollection;
use Tests\Scribe\ScribeTestCase;

/**
 * The test ledger keeps its books in USD; a CHF invoice booked at 1 is the case, and 2 is the published rate.
 */
class RepairInvoiceFxRateTest extends ScribeTestCase
{
    public function test_an_invoice_booked_at_one_is_listed_then_booked_again_at_the_published_rate(): void
    {
        $this->forgetFrancRates();
        $invoice = $this->issuedFrancInvoiceAtOne('Franc Rebook Co');
        $this->publishFrancRate(2.0);
        $originalJe = $this->issueEntries($invoice)->sole();

        $row = $this->planFor($invoice);
        $this->assertTrue($row->repairable(), (string) $row->skipReason);
        $this->assertSame(2.0, $row->rate);
        $this->assertSame(118.0, $row->totalBaseNow);
        $this->assertSame(236.0, $row->totalBaseAfter);
        $this->assertSame(1.0, (float) $invoice->refresh()->fx_rate_to_base, 'planning changes nothing');

        new RepairInvoiceFxRateAction(invoice: $invoice, rate: 2.0)->execute();

        $invoice->refresh();
        $this->assertSame(2.0, (float) $invoice->fx_rate_to_base);
        $this->assertSame(118.0, (float) $invoice->total_native, 'the amounts in its own currency never change');
        $this->assertSame(236.0, (float) $invoice->total_base);
        $this->assertSame(236.0, (float) $invoice->balance_due_base);
        $this->assertSame(200.0, (float) $invoice->lines->first()->unit_price_base);

        $this->assertSame(JournalEntryStatusEnum::REVERSED, $originalJe->refresh()->status);
        $reposted = $this->issueEntries($invoice)->where('status', JournalEntryStatusEnum::POSTED->value)
            ->whereNull('is_reversal_of')->sole();
        $this->assertSame(236.0, (float) $reposted->lines()->sum('debit_base'));
        $this->assertTrue(JournalEntry::query()->where('is_reversal_of', $originalJe->id)->exists());

        $this->assertFalse(
            collect(new MisbookedInvoiceFxRateService()->plan($this->kanvasApp, $this->company))
                ->contains(fn (InvoiceFxRepair $row): bool => $row->invoice->is($invoice)),
            'once booked again it is no longer listed'
        );
    }

    public function test_an_invoice_with_a_payment_applied_is_left_for_a_person(): void
    {
        $this->forgetFrancRates();
        $invoice = $this->issuedFrancInvoiceAtOne('Franc Paid Co');
        $this->publishFrancRate(2.0);
        $invoice->update(['paid_native' => 18.0]);

        $row = $this->planFor($invoice);
        $this->assertFalse($row->repairable());
        $this->assertStringContainsString('payments or credits', (string) $row->skipReason);

        $this->expectException(ValidationException::class);
        new RepairInvoiceFxRateAction(invoice: $invoice, rate: 2.0)->execute();
    }

    public function test_the_command_changes_nothing_without_apply(): void
    {
        $this->forgetFrancRates();
        $invoice = $this->issuedFrancInvoiceAtOne('Franc Command Co');
        $this->publishFrancRate(2.0);
        $arguments = ['app_id' => $this->kanvasApp->getId(), 'company_id' => $this->company->getId()];

        $this->artisan('scribe:repair-invoice-fx-rates', $arguments)->assertSuccessful();
        $this->assertSame(1.0, (float) $invoice->refresh()->fx_rate_to_base);

        $this->artisan('scribe:repair-invoice-fx-rates', [...$arguments, '--apply' => true])->assertSuccessful();
        $this->assertSame(2.0, (float) $invoice->refresh()->fx_rate_to_base);
    }

    private function issuedFrancInvoiceAtOne(string $customerName): Invoice
    {
        $customer = $this->seedTestOrganization($customerName);
        $draft = new CreateInvoiceAction(
            data: new InvoiceData(
                app: $this->kanvasApp,
                company: $this->company,
                billable: $customer,
                lines: new DataCollection(InvoiceLineData::class, [
                    new InvoiceLineData(
                        description: 'Consulting',
                        quantity: 1,
                        unit_price_native: 100,
                        tax_rate: 18.0,
                        tax_amount_native: 18.0,
                    ),
                ]),
                currency: 'CHF',
                fx_rate_to_base: 1.0,
                issued_date: Carbon::today(),
            ),
            user: static::$cachedUser,
        )->execute();

        return $this->issue($draft, $customer);
    }

    private function issue(Invoice $draft, Organization $customer): Invoice
    {
        return new IssueInvoiceAction($draft, $customer, static::$cachedUser)->execute();
    }

    private function planFor(Invoice $invoice): InvoiceFxRepair
    {
        return collect(new MisbookedInvoiceFxRateService()->plan($this->kanvasApp, $this->company))
            ->first(fn (InvoiceFxRepair $row): bool => $row->invoice->is($invoice));
    }

    private function issueEntries(Invoice $invoice): Builder
    {
        return JournalEntry::query()
            ->where('source_type', $invoice->document_type->journalSourceType())
            ->where('source_id', $invoice->getId());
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
            ->where('apps_id', $this->kanvasApp->getId())
            ->where(fn ($query) => $query->where('base_currency', 'CHF')->orWhere('quote_currency', 'CHF'))
            ->delete();
    }
}
