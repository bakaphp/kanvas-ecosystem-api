<?php

declare(strict_types=1);

namespace Tests\Scribe\GraphQL;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Scribe\BillingSchedules\Enums\BillingScheduleStatusEnum;
use Kanvas\Scribe\BillingSchedules\Jobs\RunBillingScheduleJob;
use Kanvas\Scribe\BillingSchedules\Models\BillingSchedule;
use Kanvas\Scribe\Invoices\Actions\CreateInvoiceAction;
use Kanvas\Scribe\Invoices\DataTransferObject\Invoice as InvoiceData;
use Kanvas\Scribe\Invoices\DataTransferObject\InvoiceLine as InvoiceLineData;
use Kanvas\Scribe\Invoices\Enums\DocumentTypeEnum;
use Kanvas\Scribe\Invoices\Enums\InvoiceDocumentStatusEnum;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Items\Models\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelData\DataCollection;
use Tests\Scribe\ScribeTestCase;

class BillingScheduleGraphQLTest extends ScribeTestCase
{
    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'accounting', 'intelligence', 'crm', 'social'];

    public function test_a_human_can_create_edit_pause_resume_and_list_a_schedule(): void
    {
        $schedule = $this->createSchedule(['end_date' => '2026-12-31']);
        $this->assertSame('MONTHLY', $schedule['cadence']);
        $this->assertSame('ACTIVE', $schedule['status']);
        $this->assertSame('2026-06-15', $schedule['next_run_at']);
        $this->assertEquals(216, $schedule['amount_per_period']);

        $updated = $this->scheduleMutation('updateScribeBillingSchedule', $schedule['id'], [
            'name' => 'Renamed retainer',
            'end_date' => null,
        ]);
        $this->assertNull($updated['end_date']);
        $this->assertSame('Renamed retainer', $updated['name']);
        $this->assertSame(
            array_map(fn (array $line): array => Arr::except($line, 'id'), $schedule['lines']),
            array_map(fn (array $line): array => Arr::except($line, 'id'), $updated['lines']),
        );

        $paused = $this->scheduleMutation('pauseScribeBillingSchedule', $schedule['id']);
        $this->assertSame('PAUSED', $paused['status']);
        new RunBillingScheduleJob(BillingSchedule::find($schedule['id']), '2026-06-15')->handle();
        $this->assertSame(0, BillingSchedule::find($schedule['id'])->runs()->count());

        $resumed = $this->scheduleMutation('resumeScribeBillingSchedule', $schedule['id']);
        $this->assertSame('ACTIVE', $resumed['status']);

        $response = $this->graphQL('
            query($id: Mixed!) {
                scribeBillingSchedules(
                    first: 1
                    where: { column: ID, operator: EQ, value: $id }
                    orderBy: [{ column: NEXT_RUN_AT, order: ASC }]
                ) {
                    data { id name next_run_at customer { id } lines { id } }
                    paginatorInfo { total currentPage }
                }
            }
        ', ['id' => $schedule['id']])->assertSuccessful()->assertGraphQLErrorFree();
        $response->assertJsonPath('data.scribeBillingSchedules.paginatorInfo.total', 1);
        $response->assertJsonPath('data.scribeBillingSchedules.data.0.id', $schedule['id']);
    }

    public function test_a_human_can_delete_a_schedule(): void
    {
        $schedule = $this->createSchedule();
        $delete = 'mutation($id: ID!) { deleteScribeBillingSchedule(id: $id) }';

        $this->graphQL($delete, ['id' => $schedule['id']])
            ->assertSuccessful()
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.deleteScribeBillingSchedule', true);

        $this->assertTrue((bool) BillingSchedule::withTrashed()->whereKey($schedule['id'])->value('is_deleted'));
        $this->graphQL('query($id: Mixed!) {
            scribeBillingSchedules(where: { column: ID, operator: EQ, value: $id }) { paginatorInfo { total } }
        }', ['id' => $schedule['id']])->assertJsonPath('data.scribeBillingSchedules.paginatorInfo.total', 0);

        $this->assertNotEmpty($this->graphQL($delete, ['id' => $schedule['id']])->json('errors'));
    }

    /**
     * source_invoice_id is unique, so the lookup has to see a deleted schedule or it tries a second insert.
     */
    public function test_an_invoice_whose_schedule_was_deleted_is_refused_with_a_reason(): void
    {
        $invoice = $this->invoice();
        $schedule = $this->makeRecurring($invoice);
        $this->graphQL('mutation($id: ID!) { deleteScribeBillingSchedule(id: $id) }', ['id' => $schedule['id']])
            ->assertGraphQLErrorFree();

        $this->graphQL($this->recurrenceMutation(), [
            'id' => $invoice->getId(),
            'input' => ['start_date' => '2026-06-15'],
        ])->assertGraphQLErrorMessage('The billing schedule for this invoice was deleted. Create a new schedule instead.');
    }

    public function test_an_invoice_becomes_one_schedule_and_each_period_keeps_its_amounts(): void
    {
        $invoice = $this->invoice()->refresh();
        $before = $invoice->getAttributes();
        $schedule = $this->makeRecurring($invoice);
        $again = $this->makeRecurring($invoice);

        $this->assertSame($schedule['id'], $again['id']);
        $this->assertSame((string) $invoice->getId(), $schedule['source_invoice']['id']);
        $this->assertSame((string) $invoice->customer_organization_id, $schedule['customer']['id']);
        $this->assertSame('USD', $schedule['currency']);
        $this->assertSame(15, $schedule['net_terms_days']);
        $this->assertSame('Monthly support', $schedule['notes']);
        $this->assertEquals($invoice->total_native, $schedule['amount_per_period']);
        $this->assertEquals(20, $schedule['lines'][0]['discount_amount']);
        $this->assertEquals(36, $schedule['lines'][0]['tax_amount']);
        $this->assertSame($before, $invoice->refresh()->getAttributes());

        $model = BillingSchedule::getById($schedule['id']);
        new RunBillingScheduleJob($model, '2026-06-15')->handle();
        new RunBillingScheduleJob($model, '2026-06-15')->handle();
        $this->assertSame(1, $model->runs()->count());
        $generated = $model->runs()->first()->invoice;
        $this->assertSame(InvoiceDocumentStatusEnum::DRAFT, $generated->document_status);
        $this->assertEquals($invoice->total_native, $generated->total_native);
        $this->assertSame('2026-06-30', $generated->due_date->toDateString());
        $this->assertSame('2026-07-15', $model->refresh()->next_run_at->toDateString());

        $response = $this->graphQL('
            query($id: Mixed!) {
                scribeBillingSchedules(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        runs(first: 1) {
                            data { period_start status attempts invoice { id document_status total_native } }
                            paginatorInfo { total }
                        }
                    }
                }
            }
        ', ['id' => $schedule['id']])->assertSuccessful()->assertGraphQLErrorFree();
        $response->assertJsonPath('data.scribeBillingSchedules.data.0.runs.paginatorInfo.total', 1);
        $response->assertJsonPath('data.scribeBillingSchedules.data.0.runs.data.0.status', 'SUBMITTED');
        $response->assertJsonPath('data.scribeBillingSchedules.data.0.runs.data.0.invoice.id', (string) $generated->getId());

        $this->graphQL($this->recurrenceMutation(), [
            'id' => $generated->getId(),
            'input' => ['start_date' => '2026-07-15'],
        ])->assertGraphQLErrorMessage('This invoice already belongs to a billing schedule. Update that schedule instead.');
    }

    public function test_the_implicit_monthly_anchor_survives_february(): void
    {
        $schedule = $this->createSchedule(['start_date' => '2026-01-31']);
        $model = BillingSchedule::getById($schedule['id']);
        $this->assertSame(31, $model->anchor_day);

        new RunBillingScheduleJob($model, '2026-03-31')->handle();
        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31'],
            $model->runs()->orderBy('period_start')->get()->map(fn ($run) => $run->period_start->toDateString())->all(),
        );
        $this->assertSame('2026-04-30', $model->refresh()->next_run_at->toDateString());
    }

    #[DataProvider('tenantColumns')]
    public function test_foreign_and_deleted_schedules_are_inaccessible(string $column): void
    {
        $owned = $this->createSchedule();
        $foreign = $this->createSchedule();
        $model = BillingSchedule::getById($foreign['id']);
        $model->{$column} = $column === 'is_deleted' ? 1 : $model->{$column} + 100000;
        $model->saveOrFail();

        $response = $this->graphQL('
            query($ids: Mixed!) {
                scribeBillingSchedules(where: { column: ID, operator: IN, value: $ids }) {
                    data { id }
                    paginatorInfo { total }
                }
            }
        ', ['ids' => [$owned['id'], $foreign['id']]])->assertSuccessful()->assertGraphQLErrorFree();
        $response->assertJsonPath('data.scribeBillingSchedules.paginatorInfo.total', 1);
        $response->assertJsonPath('data.scribeBillingSchedules.data.0.id', $owned['id']);

        foreach (['pauseScribeBillingSchedule', 'resumeScribeBillingSchedule'] as $mutation) {
            $response = $this->graphQL('mutation($id: ID!) { ' . $mutation . '(id: $id) { id } }', [
                'id' => $foreign['id'],
            ])->assertSuccessful();
            $this->assertNotEmpty($response->json('errors'));
        }

        $response = $this->graphQL('
            mutation($id: ID!, $input: ScribeUpdateBillingScheduleInput!) {
                updateScribeBillingSchedule(id: $id, input: $input) { id }
            }
        ', ['id' => $foreign['id'], 'input' => ['name' => 'Forbidden']])->assertSuccessful();
        $this->assertNotEmpty($response->json('errors'));
        $this->assertNotSame('Forbidden', $model->refresh()->name);
    }

    #[DataProvider('tenantColumns')]
    public function test_foreign_and_deleted_source_invoices_are_inaccessible(string $column): void
    {
        $invoice = $this->invoice();
        $invoice->{$column} = $column === 'is_deleted' ? 1 : $invoice->{$column} + 100000;
        $invoice->saveQuietly();

        $response = $this->graphQL($this->recurrenceMutation(), [
            'id' => $invoice->getId(),
            'input' => ['start_date' => '2026-06-15'],
        ])->assertSuccessful();
        $this->assertNotEmpty($response->json('errors'));
        $this->assertFalse(BillingSchedule::query()->where('source_invoice_id', $invoice->getId())->exists());
    }

    public static function tenantColumns(): array
    {
        return [['apps_id'], ['companies_id'], ['is_deleted']];
    }

    public function test_a_customer_and_item_from_another_tenant_cannot_be_scheduled(): void
    {
        $customer = $this->seedTestOrganization('Foreign customer');
        Organization::query()->whereKey($customer->getId())->update(['companies_id' => $this->company->getId() + 100000]);
        $response = $this->graphQL($this->createMutation(), ['input' => $this->input([
            'customer_organization_id' => $customer->getId(),
        ])])->assertSuccessful();
        $this->assertNotEmpty($response->json('errors'));

        $item = Item::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId() + 100000,
            'item_number' => 'FOREIGN-' . uniqid(),
            'name' => 'Foreign service',
            'type' => 'service',
        ]);
        $response = $this->graphQL($this->createMutation(), ['input' => $this->input([
            'lines' => [['description' => 'Invalid item', 'unit_price' => 100, 'item_id' => $item->getId()]],
        ])])->assertSuccessful();
        $this->assertNotEmpty($response->json('errors'));
    }

    public function test_an_existing_schedule_can_be_paused_after_its_item_is_deleted(): void
    {
        $item = Item::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'item_number' => 'SUPPORT-' . uniqid(),
            'name' => 'Support',
            'type' => 'service',
        ]);
        $schedule = $this->createSchedule([
            'lines' => [['description' => 'Support', 'unit_price' => 100, 'item_id' => $item->getId()]],
        ]);
        $item->softDelete();

        $paused = $this->scheduleMutation('pauseScribeBillingSchedule', $schedule['id']);
        $this->assertSame('PAUSED', $paused['status']);
        $this->assertEquals(100, $paused['amount_per_period']);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_schedule_input_is_rejected_without_saving(array $overrides): void
    {
        $input = $this->input($overrides);
        $response = $this->graphQL($this->createMutation(), ['input' => $input])->assertSuccessful();
        $this->assertNotEmpty($response->json('errors'));
        $this->assertFalse(BillingSchedule::query()->where('customer_organization_id', $input['customer_organization_id'])->exists());
    }

    public static function invalidInputs(): array
    {
        return [
            'empty lines' => [['lines' => []]],
            'invalid day' => [['anchor_day' => 32]],
            'invalid currency' => [['currency' => 'US']],
            'negative terms' => [['net_terms_days' => -1]],
            'end before start' => [['end_date' => '2026-06-01']],
            'invalid cadence' => [['cadence' => 'WEEKLY']],
            'zero quantity' => [['lines' => [['description' => 'Support', 'unit_price' => 100, 'quantity' => 0]]]],
        ];
    }

    public function test_finished_schedules_cannot_resume_and_billed_invoices_are_not_edited(): void
    {
        $schedule = $this->createSchedule(['cadence' => 'ONCE']);
        $model = BillingSchedule::getById($schedule['id']);
        new RunBillingScheduleJob($model, '2026-06-15')->handle();
        $this->assertSame(BillingScheduleStatusEnum::FINISHED, $model->refresh()->status);

        $response = $this->graphQL('mutation($id: ID!) { resumeScribeBillingSchedule(id: $id) { id } }', [
            'id' => $schedule['id'],
        ])->assertSuccessful();
        $this->assertNotEmpty($response->json('errors'));

        $monthly = $this->createSchedule();
        $model = BillingSchedule::getById($monthly['id']);
        new RunBillingScheduleJob($model, '2026-06-15')->handle();
        $invoice = $model->runs()->first()->invoice;
        $this->scheduleMutation('updateScribeBillingSchedule', $monthly['id'], [
            'lines' => [['description' => 'New price', 'unit_price' => 500]],
        ]);
        $this->assertEquals(216, $invoice->refresh()->total_native);
        $this->assertEquals(500, $model->refresh()->linesTotal());
    }

    public function test_recurrence_refuses_notes_voided_invoices_missing_customers_and_same_period(): void
    {
        foreach ([
            ['document_type' => DocumentTypeEnum::CREDIT_NOTE],
            ['document_status' => InvoiceDocumentStatusEnum::VOIDED],
            ['customer_organization_id' => null],
        ] as $attributes) {
            $invoice = $this->invoice();
            $invoice->forceFill($attributes)->saveQuietly();
            $response = $this->graphQL($this->recurrenceMutation(), [
                'id' => $invoice->getId(),
                'input' => ['start_date' => '2026-06-15'],
            ])->assertSuccessful();
            $this->assertNotEmpty($response->json('errors'));
            $this->assertFalse(BillingSchedule::query()->where('source_invoice_id', $invoice->getId())->exists());
        }

        $invoice = $this->invoice();
        foreach ([['start_date' => '2026-06-01'], ['start_date' => '2026-06-15', 'cadence' => 'ONCE']] as $input) {
            $response = $this->graphQL($this->recurrenceMutation(), ['id' => $invoice->getId(), 'input' => $input])
                ->assertSuccessful();
            $this->assertNotEmpty($response->json('errors'));
        }
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'customer_organization_id' => $this->seedTestOrganization('Recurring ' . uniqid())->getId(),
            'name' => 'Support retainer',
            'currency' => 'USD',
            'start_date' => '2026-06-15',
            'net_terms_days' => 15,
            'lines' => [[
                'description' => 'Support',
                'quantity' => 2,
                'unit_price' => 100,
                'discount_amount' => 20,
                'tax_amount' => 36,
                'tax_rate' => 18,
            ]],
        ], $overrides);
    }

    private function createSchedule(array $overrides = []): array
    {
        return $this->graphQL($this->createMutation(), ['input' => $this->input($overrides)])
            ->assertSuccessful()->assertGraphQLErrorFree()->json('data.createScribeBillingSchedule');
    }

    private function createMutation(): string
    {
        return 'mutation($input: ScribeBillingScheduleInput!) {
            createScribeBillingSchedule(input: $input) { ' . $this->scheduleFields() . ' }
        }';
    }

    private function scheduleMutation(string $mutation, string $id, ?array $input = null): array
    {
        $signature = $input !== null ? ', $input: ScribeUpdateBillingScheduleInput!' : '';
        $arguments = $input !== null ? ', input: $input' : '';

        return $this->graphQL(
            'mutation($id: ID!' . $signature . ') { ' . $mutation . '(id: $id' . $arguments . ') { '
                . $this->scheduleFields() . ' } }',
            $input !== null ? ['id' => $id, 'input' => $input] : ['id' => $id],
        )->assertSuccessful()->assertGraphQLErrorFree()->json('data.' . $mutation);
    }

    private function scheduleFields(): string
    {
        return 'id name currency cadence status next_run_at end_date amount_per_period net_terms_days notes
            customer { id } source_invoice { id }
            lines { id description quantity unit_price discount_amount tax_rate tax_amount }';
    }

    private function invoice(): Invoice
    {
        return new CreateInvoiceAction(
            data: new InvoiceData(
                app: $this->kanvasApp,
                company: $this->company,
                billable: $this->seedTestOrganization('Invoice customer ' . uniqid()),
                lines: new DataCollection(InvoiceLineData::class, [
                    new InvoiceLineData(
                        description: 'Support',
                        quantity: 2,
                        unit_price_native: 100,
                        discount_amount_native: 20,
                        tax_amount_native: 36,
                        tax_rate: 18,
                    ),
                ]),
                currency: 'USD',
                fx_rate_to_base: 1.0,
                net_terms_days: 15,
                issued_date: Carbon::parse('2026-06-01'),
                notes: 'Monthly support',
            ),
            user: static::$cachedUser,
        )->execute();
    }

    private function recurrenceMutation(): string
    {
        return 'mutation($id: ID!, $input: ScribeInvoiceRecurrenceInput!) {
            makeScribeInvoiceRecurring(id: $id, input: $input) { ' . $this->scheduleFields() . ' }
        }';
    }

    private function makeRecurring(Invoice $invoice): array
    {
        return $this->graphQL($this->recurrenceMutation(), [
            'id' => $invoice->getId(),
            'input' => ['start_date' => '2026-06-15'],
        ])->assertSuccessful()->assertGraphQLErrorFree()->json('data.makeScribeInvoiceRecurring');
    }
}
