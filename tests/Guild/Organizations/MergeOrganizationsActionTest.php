<?php

declare(strict_types=1);

namespace Tests\Guild\Organizations;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Organizations\Actions\LinkOrganizationToCompanyAction;
use Kanvas\Guild\Organizations\Actions\MergeOrganizationsAction;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Guild\Organizations\Models\OrganizationPeople;
use Kanvas\NervousSystem\Ledger\Models\Event;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Payments\Models\Payment;
use Kanvas\Scribe\Payments\Services\CustomerCreditService;
use Kanvas\Scribe\SalesOrders\Intake\Services\CustomerPoLineMatcher;
use RuntimeException;
use Tests\TestCase;

/**
 * Covers the bulk-merge cleanup mechanism used after PDF ingest creates duplicate Guild Org rows.
 * Tests the data-corrupting paths — FK rewrites across Scribe + Guild — and the guard clauses
 * that prevent operator mistakes.
 */
class MergeOrganizationsActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'ecosystem', 'crm', 'accounting', 'intelligence', 'workflow'];

    private Apps $kanvasApp;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kanvasApp = app(Apps::class);
        $this->company = static::$cachedUser->getCurrentCompany();
    }

    public function test_rewrites_scribe_fks_when_merging(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');

        // Insert bill + expense + invoice pointing at source — minimal columns so we don't need full COA
        $billId = DB::connection('accounting')->table('bills')->insertGetId(
            $this->minimalAccountingRow(['vendor_organization_id' => $source->id, 'bill_number' => 'B-1'])
            + $this->billDefaults(),
        );
        $expenseId = DB::connection('accounting')->table('expenses')->insertGetId(
            $this->minimalAccountingRow(['vendor_organization_id' => $source->id])
            + $this->expenseDefaults(),
        );
        $invoiceId = DB::connection('accounting')->table('invoices')->insertGetId(
            $this->minimalAccountingRow(['customer_organization_id' => $source->id, 'invoice_number' => 'I-1'])
            + $this->invoiceDefaults(),
        );

        new MergeOrganizationsAction(
            source: $source,
            target: $target,
            user: static::$cachedUser,
        )->execute();

        // Scribe FKs rewritten
        $this->assertSame(
            (int) $target->id,
            (int) DB::connection('accounting')->table('bills')->where('id', $billId)->value('vendor_organization_id'),
        );
        $this->assertSame(
            (int) $target->id,
            (int) DB::connection('accounting')->table('expenses')->where('id', $expenseId)->value('vendor_organization_id'),
        );
        $this->assertSame(
            (int) $target->id,
            (int) DB::connection('accounting')->table('invoices')->where('id', $invoiceId)->value('customer_organization_id'),
        );

        // Source soft-deleted
        $source->refresh();
        $this->assertTrue((bool) $source->is_deleted, 'source should be soft-deleted after merge.');
    }

    public function test_dedupes_organizations_peoples_when_target_already_has_the_same_person(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');

        // Pretend peoples_id=1234 is on both
        OrganizationPeople::create([
            'organizations_id' => $source->id,
            'peoples_id' => 1234,
            'created_at' => Carbon::now(),
        ]);
        OrganizationPeople::create([
            'organizations_id' => $target->id,
            'peoples_id' => 1234,
            'created_at' => Carbon::now(),
        ]);
        // peoples_id=5678 only on source — should rebind
        OrganizationPeople::create([
            'organizations_id' => $source->id,
            'peoples_id' => 5678,
            'created_at' => Carbon::now(),
        ]);

        new MergeOrganizationsAction(
            source: $source,
            target: $target,
            user: static::$cachedUser,
        )->execute();

        // Source has no rows left
        $this->assertSame(
            0,
            OrganizationPeople::query()->where('organizations_id', $source->id)->count(),
            'source pivot rows should be either rebound or deleted.',
        );
        // Target has both peoples
        $this->assertSame(
            2,
            OrganizationPeople::query()->where('organizations_id', $target->id)->count(),
            'target should have both peoples (one pre-existing, one rebound from source).',
        );
    }

    public function test_rebinds_employment_history_to_target(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');

        $ehId = DB::connection('crm')->table('peoples_employment_history')->insertGetId([
            'apps_id' => $this->kanvasApp->getId(),
            'peoples_id' => 4242,
            'organizations_id' => $source->id,
            'position' => 'Engineer',
            'start_date' => '2020-01-01',
            'end_date' => null,
            'status' => 1,
            'is_deleted' => 0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        new MergeOrganizationsAction(
            source: $source,
            target: $target,
            user: static::$cachedUser,
        )->execute();

        $this->assertSame(
            (int) $target->id,
            (int) DB::connection('crm')->table('peoples_employment_history')->where('id', $ehId)->value('organizations_id'),
            'employment history should follow the merge to the target org.',
        );
    }

    public function test_adopts_custom_fields_only_when_target_lacks_them(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');

        $source->set('salesforce_account_id', '001xxSOURCE');
        $target->set('salesforce_account_id', '001xxTARGET'); // conflict — target already has one

        $source->set('some_other_field', 'adopt-me');

        new MergeOrganizationsAction(
            source: $source,
            target: $target,
            user: static::$cachedUser,
        )->execute();

        $target->refresh();
        $this->assertSame('001xxTARGET', $target->get('salesforce_account_id'), 'a field both rows have is left as a conflict.');
        $this->assertSame('adopt-me', $target->get('some_other_field'), 'a field only source has is adopted onto target.');
    }

    public function test_records_audit_trail_on_merge(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');

        new MergeOrganizationsAction(
            source: $source,
            target: $target,
            user: static::$cachedUser,
        )->execute();

        $source->refresh();
        $this->assertSame(
            (int) $target->id,
            (int) $source->merged_into_organization_id,
            'the merged-away org records which survivor it became.',
        );

        $event = Event::query()
            ->where('event_type', 'guild.organization.merged')
            ->where('source_entity_type', Organization::class)
            ->where('source_entity_id', (int) $target->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($event, 'a ledger event records the merge.');
        $payload = (array) $event->payload;
        $this->assertSame((int) $source->id, $payload['source_organization_id']);
        $this->assertSame((int) $target->id, $payload['target_organization_id']);
    }

    public function test_rejects_cross_tenant_merge(): void
    {
        $source = $this->seedOrganization('ACME Source');

        // Build a fake target in a different tenant
        $target = $this->seedOrganization('ACME Target');
        $target->companies_id = $this->company->getId() + 9999;
        $target->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/across tenants/');

        new MergeOrganizationsAction(
            source: $source,
            target: $target,
            user: static::$cachedUser,
        )->execute();
    }

    public function test_rejects_self_merge_and_deleted_source(): void
    {
        $sameOrg = $this->seedOrganization('ACME');

        $threwSelf = false;

        try {
            new MergeOrganizationsAction(
                source: $sameOrg,
                target: $sameOrg,
                user: static::$cachedUser,
            )->execute();
        } catch (RuntimeException) {
            $threwSelf = true;
        }
        $this->assertTrue($threwSelf, 'merge into self should be rejected.');

        // Deleted source guard
        $deletedSource = $this->seedOrganization('ACME Deleted');
        $deletedSource->is_deleted = true;
        $deletedSource->save();
        $target = $this->seedOrganization('ACME Target');

        $threwDeleted = false;

        try {
            new MergeOrganizationsAction(
                source: $deletedSource,
                target: $target,
                user: static::$cachedUser,
            )->execute();
        } catch (RuntimeException) {
            $threwDeleted = true;
        }
        $this->assertTrue($threwDeleted, 'merging an already-deleted source should be rejected.');
    }

    public function test_moves_everything_else_that_points_at_the_customer(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');
        $orderId = $this->seedSalesOrder($source, 'PO-100');
        $creditId = DB::connection('accounting')->table('payments')->insertGetId($this->creditRow($source));
        $linked = Companies::factory()->create();
        new LinkOrganizationToCompanyAction($source, $linked)->execute();

        $approvers = DB::connection('crm')->table('organization_approvers');
        foreach ([[$source, 501], [$source, 502], [$target, 501]] as [$organization, $userId]) {
            (clone $approvers)->insert([
                'organizations_id' => $organization->id,
                'users_id' => $userId,
                'created_at' => Carbon::now(),
            ]);
        }

        $relations = DB::connection('crm')->table('organizations_related');
        foreach ([[$source->id, 701], [$target->id, 701], [$source->id, $target->id], [702, $source->id]] as [$one, $other]) {
            (clone $relations)->insert(['organizations_id' => $one, 'related_organizations_id' => $other]);
        }

        $source->set(CustomerPoLineMatcher::REFERENCES_FIELD, [
            '111' => ['variant_id' => 1],
            '222' => ['variant_id' => 2],
        ]);
        $target->set(CustomerPoLineMatcher::REFERENCES_FIELD, ['222' => ['variant_id' => 9]]);

        new MergeOrganizationsAction($source, $target, static::$cachedUser)->execute();

        $accounting = DB::connection('accounting');
        $this->assertSame(
            (int) $target->id,
            (int) $accounting->table('sales_orders')->where('id', $orderId)->value('customer_organization_id')
        );
        $this->assertSame(
            (int) $target->id,
            new CustomerCreditService()->organizationId(Payment::getById($creditId, $this->kanvasApp))
        );
        $this->assertSame(
            [501, 502],
            (clone $approvers)->where('organizations_id', $target->id)->orderBy('users_id')->pluck('users_id')
                ->map(fn (mixed $id): int => (int) $id)->all()
        );
        $this->assertSame(0, (clone $approvers)->where('organizations_id', $source->id)->count());
        $this->assertSame($linked->getId(), (int) $target->refresh()->linked_companies_id);
        $this->assertSame(1, (clone $relations)->where('organizations_id', $target->id)->count());
        $this->assertSame(1, (clone $relations)->where('related_organizations_id', $target->id)->count());
        $this->assertSame(0, (clone $relations)->where('organizations_id', $source->id)->count());

        $codes = $target->get(CustomerPoLineMatcher::REFERENCES_FIELD);
        $this->assertSame(1, $codes['111']['variant_id']);
        $this->assertSame(9, $codes['222']['variant_id']);
    }

    public function test_refuses_when_both_hold_a_standing_order_for_the_same_po(): void
    {
        $source = $this->seedOrganization('ACME Source');
        $target = $this->seedOrganization('ACME Target');
        $orderId = $this->seedSalesOrder($source, 'PO-200');
        $this->seedSalesOrder($target, 'PO-200');

        try {
            new MergeOrganizationsAction($source, $target, static::$cachedUser)->execute();
            $this->fail('The merge should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('PO-200', $e->getMessage());
        }

        $this->assertFalse((bool) $source->refresh()->is_deleted);
        $this->assertSame(
            (int) $source->id,
            (int) DB::connection('accounting')->table('sales_orders')->where('id', $orderId)
                ->value('customer_organization_id')
        );
    }

    // ─────────────────────── fixtures ───────────────────────

    private function seedSalesOrder(Organization $customer, string $poNumber): int
    {
        return DB::connection('accounting')->table('sales_orders')->insertGetId([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'uuid' => (string) Str::uuid(),
            'customer_organization_id' => $customer->id,
            'customer_po_number' => $poNumber,
            'order_number' => 'SO-' . Str::random(8),
            'po_source' => 'customer_po',
            'document_status' => 'received',
            'currency' => 'USD',
            'received_at' => Carbon::now(),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function creditRow(Organization $customer): array
    {
        return [
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => static::$cachedUser->getId(),
            'uuid' => (string) Str::uuid(),
            'direction' => 'inbound',
            'status' => 'cleared',
            'amount_native' => 10,
            'amount_base' => 10,
            'fx_rate_to_base' => 1,
            'payment_date' => Carbon::today(),
            'method' => 'bank_transfer',
            'currency' => 'USD',
            'metadata' => json_encode([
                CustomerCreditService::METADATA_KEY => CustomerCreditService::marker(
                    $customer->getId(),
                    AccountSubTypeEnum::CUSTOMER_PREPAYMENTS
                ),
            ]),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ];
    }

    private function seedOrganization(string $name): Organization
    {
        return Organization::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => static::$cachedUser->getId(),
            'name' => $name,
            'address' => '',
            'total_employees' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function minimalAccountingRow(array $extra): array
    {
        return $extra + [
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'uuid' => (string) Str::uuid(),
            'currency' => 'USD',
            'fx_rate_to_base' => 1.0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function billDefaults(): array
    {
        return [
            'document_status' => 'draft',
            'subtotal_native' => 100,
            'tax_native' => 0,
            'discount_native' => 0,
            'total_native' => 100,
            'paid_native' => 0,
            'balance_due_native' => 100,
            'subtotal_base' => 100,
            'tax_base' => 0,
            'discount_base' => 0,
            'total_base' => 100,
            'paid_base' => 0,
            'balance_due_base' => 100,
            'source' => 'kanvas',
            'origin' => 'kanvas',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseDefaults(): array
    {
        return [
            'status' => 'draft',
            'expense_date' => Carbon::today(),
            'paid_by' => 'company_card',
            'reimbursement_status' => 'not_applicable',
            'subtotal_native' => 50,
            'tax_native' => 0,
            'total_native' => 50,
            'subtotal_base' => 50,
            'tax_base' => 0,
            'total_base' => 50,
            'source' => 'kanvas',
            'origin' => 'kanvas',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceDefaults(): array
    {
        return [
            'document_type' => 'invoice',
            'document_status' => 'draft',
            'tax_calculation_mode' => 'exclusive',
            'delivery_status' => 'not_applicable',
            'net_terms_days' => 30,
            'subtotal_native' => 200,
            'tax_native' => 0,
            'discount_native' => 0,
            'total_native' => 200,
            'paid_native' => 0,
            'balance_due_native' => 200,
            'subtotal_base' => 200,
            'tax_base' => 0,
            'discount_base' => 0,
            'total_base' => 200,
            'paid_base' => 0,
            'balance_due_base' => 200,
            'source' => 'kanvas',
            'origin' => 'kanvas',
        ];
    }
}
