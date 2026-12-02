<?php

declare(strict_types=1);

namespace Tests\Scribe\Search;

use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Expenses\Models\Expense;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Kanvas\Scribe\Quotes\Models\Quote;
use Kanvas\Scribe\SalesReceipts\Models\SalesReceipt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\ActsAsAppOwner;

/**
 * `@search` reads from the engine and skips `fromCompany`, so what `search()` puts on the builder is the whole
 * tenant scope of a document search.
 */
final class ScribeSearchScopeTest extends TestCase
{
    use ActsAsAppOwner;

    /**
     * @return array<string, array{class-string}>
     */
    public static function documents(): array
    {
        return [
            'invoice' => [Invoice::class],
            'quote' => [Quote::class],
            'bill' => [Bill::class],
            'expense' => [Expense::class],
            'sales receipt' => [SalesReceipt::class],
        ];
    }

    #[DataProvider('documents')]
    public function test_a_user_searches_their_own_company(string $document): void
    {
        $wheres = $this->scopeOf($document);

        $this->assertSame(app(Apps::class)->getId(), $wheres['apps_id']);
        $this->assertSame(auth()->user()->getCurrentCompany()->getId(), $wheres['companies_id']);
    }

    #[DataProvider('documents')]
    public function test_an_app_owner_on_the_app_key_at_a_location_searches_that_locations_company(string $document): void
    {
        $branch = $this->createUser()->getCurrentCompany()->defaultBranch()->firstOrFail();
        $this->actingAsAppOwner();
        app()->instance(AppKey::class, app(Apps::class)->keys()->firstOrFail());
        app()->scoped(CompaniesBranches::class, fn (): CompaniesBranches => $branch);

        $wheres = $this->scopeOf($document);

        $this->assertSame(app(Apps::class)->getId(), $wheres['apps_id']);
        $this->assertSame(
            $branch->companies_id,
            $wheres['companies_id'] ?? null,
            'An owner working at a location must not search every company of the app.'
        );
    }

    #[DataProvider('documents')]
    public function test_an_app_owner_on_the_app_key_with_no_location_searches_the_whole_app(string $document): void
    {
        $this->actingAsAppOwner();
        app()->instance(AppKey::class, app(Apps::class)->keys()->firstOrFail());

        $wheres = $this->scopeOf($document);

        $this->assertSame(app(Apps::class)->getId(), $wheres['apps_id']);
        $this->assertArrayNotHasKey('companies_id', $wheres);
    }

    /**
     * @param class-string $document
     *
     * @return array<string, mixed> field => value
     */
    private function scopeOf(string $document): array
    {
        return array_column($document::search('lookup')->wheres, 'value', 'field');
    }
}
