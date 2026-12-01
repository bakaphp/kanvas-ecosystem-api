<?php

declare(strict_types=1);

namespace App\Console\Commands\Scribe;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Scribe\Ledger\Enums\AccountSubTypeEnum;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\Ledger\Services\ChartOfAccountsSeederService;

/**
 * Gives every company that already has a chart the accounts added to the canonical chart since it was seeded.
 * Run once on deploy when a release adds an account sub-type; safe to run again.
 */
class BackfillChartAccountsCommand extends Command
{
    use KanvasJobsTrait;

    /** The accounts a payment with customer withholdings posts to; a chart seeded before them has neither. */
    private const array DEFAULT_SUB_TYPES = [
        AccountSubTypeEnum::SALES_TAX_WITHHELD_BY_CUSTOMERS,
        AccountSubTypeEnum::INCOME_TAX_WITHHELD_BY_CUSTOMERS,
    ];

    protected $signature = 'kanvas-scribe:backfill-chart-accounts
        {--sub-type=* : Account sub-types to add (default: the accounts for tax withheld by customers)}
        {--dry-run : List the companies without adding anything}';

    protected $description = 'Adds newly introduced chart accounts to every company that already has a chart';

    public function handle(): int
    {
        $subTypes = $this->option('sub-type') === []
            ? self::DEFAULT_SUB_TYPES
            : array_map(AccountSubTypeEnum::from(...), $this->option('sub-type'));

        $charts = Account::query()
            ->where('account_sub_type', AccountSubTypeEnum::ACCOUNTS_RECEIVABLE->value)
            ->where('is_deleted', 0)
            ->get(['apps_id', 'companies_id', 'currency']);

        $added = 0;

        foreach ($charts as $chart) {
            $this->overwriteAppService(Apps::getById((int) $chart->apps_id));

            if ($this->option('dry-run')) {
                $this->line("app {$chart->apps_id} company {$chart->companies_id} ({$chart->currency})");

                continue;
            }

            $added += new ChartOfAccountsSeederService()->seedMissing(
                (int) $chart->apps_id,
                (int) $chart->companies_id,
                (string) $chart->currency,
                $subTypes,
            );
        }

        $this->info("{$charts->count()} chart(s) checked, {$added} account(s) added.");

        return self::SUCCESS;
    }
}
