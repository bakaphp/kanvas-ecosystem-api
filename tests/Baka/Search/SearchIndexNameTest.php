<?php

declare(strict_types=1);

namespace Tests\Baka\Search;

use Kanvas\Apps\Models\Apps;
use Kanvas\Scribe\Bills\Models\Bill;
use Kanvas\Scribe\Invoices\Models\Invoice;
use Mockery;
use Tests\TestCase;

/**
 * `ResolvesSearchIndex::searchIndexName()`: an app may name its own index for a model in a setting.
 */
final class SearchIndexNameTest extends TestCase
{
    public function test_an_app_that_named_its_own_index_gets_it_under_the_prefix(): void
    {
        $invoice = new Invoice();
        $invoice->setRelation('app', $this->appWith(['app_custom_scribe_invoice_index' => 'acme_invoices']));

        $this->assertSame(config('scout.prefix') . 'acme_invoices', $invoice->searchableAs());
    }

    public function test_without_a_setting_the_default_name_is_used(): void
    {
        $bill = new Bill();
        $bill->setRelation('app', $this->appWith([]));

        $this->assertSame(config('scout.prefix') . 'scribe_bill_index', $bill->searchableAs());
    }

    /**
     * @param array<string, string> $settings
     */
    private function appWith(array $settings): Apps
    {
        $app = Mockery::mock(Apps::class)->makePartial();
        $app->shouldReceive('get')->andReturnUsing(static fn (string $key): ?string => $settings[$key] ?? null);

        return $app;
    }
}
