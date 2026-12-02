<?php

declare(strict_types=1);

namespace Tests\Scribe\Invoices;

use Illuminate\Testing\TestResponse;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Scribe\Approvals\Actions\SeedScribeApprovalPoliciesAction;
use Kanvas\Scribe\Invoices\Actions\IssueInvoiceAction;
use Kanvas\Scribe\Invoices\Actions\SubmitInvoiceForApprovalAction;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Tests\Scribe\ElectronicInvoicing\EcfTestCase;

/**
 * A draft invoice is changed line by line from the screen, in place, and under the same rules whichever way
 * the edit comes in: an approval it waits on is asked again, an issued invoice is left alone.
 */
class AdjustInvoiceLinesTest extends EcfTestCase
{
    private const string ADJUST = '
        mutation ($id: ID!, $operations: [ScribeDocumentLineChangeInput!]!, $reason: String) {
            adjustScribeInvoiceLines(id: $id, operations: $operations, reason: $reason) {
                id
                document_status
                subtotal_native
                tax_native
                total_native
                metadata
                lines { description quantity unit_price_native tax_amount_native }
            }
        }';

    public function test_a_drafts_lines_are_added_changed_and_removed_in_place(): void
    {
        $draft = $this->draftInvoice($this->customer(), null, [[1000.0, 180.0], [200.0, 0.0]]);
        [$consulting, $extra] = $draft->lines->all();

        $edited = $this->adjust($draft, [
            ['op' => 'UPDATE', 'line_id' => $consulting->id, 'quantity' => 2],
            ['op' => 'REMOVE', 'line_id' => $extra->id],
            ['op' => 'ADD', 'description' => 'Soporte', 'unit_price' => 100, 'tax_rate' => 18],
        ], 'Client asked for a second month')->assertSuccessful()->json('data.adjustScribeInvoiceLines');

        $this->assertSame((string) $draft->getId(), $edited['id'], 'A draft is rewritten, not replaced.');
        $this->assertSame('DRAFT', $edited['document_status']);
        $this->assertSame(
            [[2, 1000.0, 360.0], [1, 100.0, 18.0]],
            array_map(
                static fn (array $line): array => [
                    $line['quantity'],
                    (float) $line['unit_price_native'],
                    (float) $line['tax_amount_native'],
                ],
                $edited['lines']
            ),
            'The tax follows the quantity, and a new line gets the tax its rate gives.'
        );
        $this->assertEqualsWithDelta(2478.0, (float) $edited['total_native'], 0.001);
        $this->assertSame(['update', 'remove', 'add'], array_column($edited['metadata']['line_changes'], 'op'));
        $this->assertSame('Client asked for a second month', $edited['metadata']['line_changes'][0]['reason']);
    }

    public function test_an_edit_from_the_screen_asks_the_approver_again(): void
    {
        new SeedScribeApprovalPoliciesAction(
            app: $this->kanvasApp,
            company: $this->company,
            defaultApprover: static::$cachedUser,
        )->execute();
        $draft = $this->draftInvoice($this->customer(), null);
        new SubmitInvoiceForApprovalAction($draft, static::$cachedUser)->execute();
        $firstRequest = $draft->refresh()->pendingApproval();
        $this->assertNotNull($firstRequest);

        $this->adjust($draft, [['op' => 'UPDATE', 'line_id' => $draft->lines->first()->id, 'quantity' => 3]])
            ->assertSuccessful();

        $draft->refresh();
        $this->assertSame(ApprovalStatusEnum::CANCELLED, $firstRequest->refresh()->status);
        $this->assertNotNull($draft->pendingApproval(), 'The approver is asked about the lines as they are now.');
        $this->assertNotSame($firstRequest->getId(), $draft->pendingApproval()->getId());
        $this->assertEqualsWithDelta(3540.0, (float) $draft->total_native, 0.001);
    }

    public function test_the_full_edit_mutation_follows_the_same_rules(): void
    {
        new SeedScribeApprovalPoliciesAction(
            app: $this->kanvasApp,
            company: $this->company,
            defaultApprover: static::$cachedUser,
        )->execute();
        $customer = $this->customer();
        $draft = $this->draftInvoice($customer, null);
        new SubmitInvoiceForApprovalAction($draft, static::$cachedUser)->execute();
        $firstRequest = $draft->refresh()->pendingApproval();

        $this->graphQL('
            mutation ($id: ID!, $input: ScribeInvoiceInput!) {
                updateScribeInvoice(id: $id, input: $input) { id total_native }
            }', [
            'id' => $draft->getId(),
            'input' => [
                'customer_organization_id' => $customer->getId(),
                'currency' => 'DOP',
                'lines' => [['description' => 'Otra', 'quantity' => 1, 'unit_price_native' => 250]],
            ],
        ], headers: $this->asTheCompany())
            ->assertSuccessful()
            ->assertJsonPath('data.updateScribeInvoice.id', (string) $draft->getId());

        $this->assertSame(ApprovalStatusEnum::CANCELLED, $firstRequest->refresh()->status);
        $this->assertNotNull($draft->refresh()->pendingApproval());
        $this->assertEqualsWithDelta(250.0, (float) $draft->total_native, 0.001);
    }

    public function test_a_drafts_notes_are_set_without_touching_its_lines_or_its_approval(): void
    {
        new SeedScribeApprovalPoliciesAction(
            app: $this->kanvasApp,
            company: $this->company,
            defaultApprover: static::$cachedUser,
        )->execute();
        $customer = $this->customer();
        $draft = $this->draftInvoice($customer, null);
        new SubmitInvoiceForApprovalAction($draft, static::$cachedUser)->execute();
        $request = $draft->refresh()->pendingApproval();
        $lineId = $draft->lines->first()->id;
        $setNotes = '
            mutation ($id: ID!, $notes: String) {
                updateScribeInvoiceNotes(id: $id, notes: $notes) { notes internal_notes total_native lines { id } }
            }';

        $this->graphQL($setNotes, ['id' => $draft->getId(), 'notes' => ' PO 3848 '], headers: $this->asTheCompany())
            ->assertJsonPath('data.updateScribeInvoiceNotes', [
                'notes' => 'PO 3848',
                'internal_notes' => null,
                'total_native' => '1180.00',
                'lines' => [['id' => (string) $lineId]],
            ]);
        $this->assertSame(ApprovalStatusEnum::PENDING, $request->refresh()->status, 'A note is not what was approved.');

        $issued = new IssueInvoiceAction($this->draftInvoice($customer, null), $customer, static::$cachedUser)
            ->execute();
        $onIssued = $this->graphQL(
            $setNotes,
            ['id' => $issued->getId(), 'notes' => 'Changed'],
            headers: $this->asTheCompany()
        );

        $this->assertStringContainsString('not a draft', (string) $onIssued->json('errors.0.message'));

        $this->graphQL('
            query ($id: Mixed) {
                scribeInvoices(where: { column: ID, value: $id }) { data { id notes } }
            }', ['id' => $draft->getId()], headers: $this->asTheCompany())
            ->assertJsonPath('data.scribeInvoices.data', [['id' => (string) $draft->getId(), 'notes' => 'PO 3848']]);
    }

    public function test_what_cannot_be_changed_is_left_as_it_was(): void
    {
        $customer = $this->customer();
        $draft = $this->draftInvoice($customer, null);
        $line = $draft->lines->first();
        $refused = [
            'Line 999999 is not on this invoice.' => [['op' => 'UPDATE', 'line_id' => 999999, 'quantity' => 1]],
            'A quantity has to be more than zero.' => [['op' => 'UPDATE', 'line_id' => $line->id, 'quantity' => 0]],
            'An invoice needs at least one line: discard the draft instead.' => [
                ['op' => 'REMOVE', 'line_id' => $line->id],
            ],
        ];

        foreach ($refused as $message => $operations) {
            $this->adjust($draft, $operations)->assertGraphQLErrorMessage($message);
        }

        $this->assertEqualsWithDelta(1180.0, (float) $draft->refresh()->total_native, 0.001);

        $issued = new IssueInvoiceAction($this->draftInvoice($customer, null), $customer, static::$cachedUser)
            ->execute();
        $onIssued = $this->adjust($issued, [
            ['op' => 'UPDATE', 'line_id' => $issued->lines->first()->id, 'quantity' => 2],
        ]);

        $this->assertStringContainsString('not a draft', (string) $onIssued->json('errors.0.message'));
        $this->assertNotSame(InvoiceDocumentStatusEnum::DRAFT, $issued->refresh()->document_status);
        $this->assertEqualsWithDelta(1180.0, (float) $issued->total_native, 0.001);
    }

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function adjust(Invoice $invoice, array $operations, ?string $reason = null): TestResponse
    {
        return $this->graphQL(
            self::ADJUST,
            ['id' => $invoice->getId(), 'operations' => $operations, 'reason' => $reason],
            headers: $this->asTheCompany()
        );
    }

    /**
     * @return array<string, string>
     */
    private function asTheCompany(): array
    {
        return ['X-Kanvas-Location' => $this->company->defaultBranch->uuid];
    }
}
