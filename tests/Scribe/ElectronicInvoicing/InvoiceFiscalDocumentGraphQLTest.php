<?php

declare(strict_types=1);

namespace Tests\Scribe\ElectronicInvoicing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kanvas\Scribe\ElectronicInvoicing\Enums\EcfStatusEnum;
use Kanvas\Scribe\ElectronicInvoicing\Jobs\SubmitEcfJob;
use Kanvas\Scribe\ElectronicInvoicing\Support\EcfCompliance;
use Kanvas\Scribe\Invoices\Actions\IssueInvoiceAction;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Tests\Stubs\Scribe\FakeEcfProvider;

/**
 * A screen shows where an invoice stands with the tax authority without a second call: the fiscal number, the
 * status, the code and link that verify it, and why it was refused.
 */
class InvoiceFiscalDocumentGraphQLTest extends EcfTestCase
{
    private const string LIST = '
        query ($numbers: Mixed) {
            scribeInvoices(
                where: { column: INVOICE_NUMBER, operator: IN, value: $numbers }
                orderBy: [{ column: ID, order: ASC }]
            ) {
                data {
                    invoice_number
                    fiscal_document {
                        number country document_type document_type_label status
                        security_code qr_url messages signed_at environment burned needs_review
                    }
                }
            }
        }';

    public function test_an_accepted_e_cf_shows_its_number_status_and_how_to_verify_it(): void
    {
        FakeEcfProvider::$pdfBase64 = null;
        $accepted = $this->issued();
        new SubmitEcfJob($this->kanvasApp, EcfCompliance::current($accepted))->handle();
        $waiting = $this->issued();

        DB::connection('accounting')->enableQueryLog();
        $rows = $this->invoices([$accepted->invoice_number, $waiting->invoice_number]);
        $fiscalQueries = array_filter(
            DB::connection('accounting')->getQueryLog(),
            static fn (array $query): bool => str_contains($query['query'], 'from `fiscal_documents`')
        );

        $fiscal = $rows[0]['fiscal_document'];
        $this->assertSame($accepted->invoice_number, $fiscal['number']);
        $this->assertSame('ACCEPTED', $fiscal['status']);
        $this->assertSame('ABC123', $fiscal['security_code']);
        $this->assertSame(EcfCompliance::read($accepted->refresh())['qr_url'], $fiscal['qr_url']);
        $this->assertSame('DO', $fiscal['country']);
        $this->assertNotNull($fiscal['document_type_label']);
        $this->assertNotNull($fiscal['signed_at']);
        $this->assertFalse($fiscal['burned']);
        $this->assertContains($rows[1]['fiscal_document']['status'], ['DRAFT', 'SENDING', 'PENDING']);
        $this->assertCount(1, $fiscalQueries, 'A page of invoices reads its fiscal documents in one query.');
    }

    public function test_a_refused_e_cf_says_why_and_a_draft_has_none(): void
    {
        FakeEcfProvider::$submitStatus = EcfStatusEnum::REJECTED;
        FakeEcfProvider::$messages = ['RNC del comprador no válido'];
        $refused = $this->issued();
        new SubmitEcfJob($this->kanvasApp, EcfCompliance::current($refused))->handle();

        $fiscal = $this->invoices([$refused->invoice_number])[0]['fiscal_document'];

        $this->assertSame('REJECTED', $fiscal['status']);
        $this->assertSame(['RNC del comprador no válido'], $fiscal['messages']);
        $this->assertTrue($fiscal['burned']);

        $draft = $this->draftInvoice($this->customer());
        $this->assertNull($draft->fiscalDocument, 'No fiscal number was ever taken for it.');
    }

    public function test_an_invalid_provider_timestamp_uses_the_stored_signature_time(): void
    {
        $invoice = $this->issued();
        $fiscal = EcfCompliance::current($invoice);
        $fiscal->mergeAuthorityData(['signed_at' => 'not a timestamp']);

        foreach ([Carbon::parse('2026-11-30 09:15:00'), null] as $stored) {
            $fiscal->signed_at = $stored;
            $fiscal->saveOrFail();

            $response = $this->graphQL(
                self::LIST,
                ['numbers' => [$invoice->invoice_number]],
                headers: ['X-Kanvas-Location' => $this->company->defaultBranch->uuid]
            )->assertSuccessful()->assertJsonMissingPath('errors');

            $reported = $response->json('data.scribeInvoices.data.0.fiscal_document.signed_at');
            $this->assertSame(
                $stored?->toDateTimeString(),
                $reported !== null ? Carbon::parse($reported)->toDateTimeString() : null
            );
        }
    }

    private function issued(): Invoice
    {
        $customer = $this->customer();

        return new IssueInvoiceAction(
            invoice: $this->draftInvoice($customer),
            billable: $customer,
            user: static::$cachedUser,
        )->execute();
    }

    /**
     * @param list<string> $numbers
     *
     * @return list<array<string, mixed>>
     */
    private function invoices(array $numbers): array
    {
        return $this->graphQL(
            self::LIST,
            ['numbers' => $numbers],
            headers: ['X-Kanvas-Location' => $this->company->defaultBranch->uuid]
        )->assertSuccessful()->json('data.scribeInvoices.data');
    }
}
