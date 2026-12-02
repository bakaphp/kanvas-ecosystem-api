<?php

declare(strict_types=1);

namespace Kanvas\Scribe\Reports\Repositories;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Kanvas\Scribe\Ledger\Enums\AccountTypeEnum;
use Kanvas\Scribe\Ledger\Models\Account;
use Kanvas\Scribe\Reports\DataTransferObject\ProfitAndLossData;
use Kanvas\Scribe\Reports\DataTransferObject\ReportLineItem;
use Kanvas\Scribe\Reports\DataTransferObject\ReportSection;
use Kanvas\Scribe\Reports\Repositories\Concerns\LoadsChartAccounts;
use Spatie\LaravelData\DataCollection;

/**
 * P&L for [period_start, period_end]:
 *
 *   Revenue (CR-normal, displayed positive)
 *   - COGS (DR-normal, displayed positive but reduces gross)
 *   = Gross Profit
 *   - Operating Expenses
 *   = Operating Income
 *   +/- Other Income/Expense
 *   = Net Income
 */
class ProfitAndLossRepository
{
    use LoadsChartAccounts;

    public function __construct(
        protected readonly AccountActivityRepository $activity = new AccountActivityRepository(),
    ) {
    }

    public function generate(
        AppInterface $app,
        CompanyInterface $company,
        Carbon $periodStart,
        Carbon $periodEnd,
        string $currency = 'USD',
    ): ProfitAndLossData {
        $accounts = $this->loadActiveAccounts($app, $company);
        $activity = $this->activity->getActivityBetween(
            $app,
            $company,
            $accounts->pluck('id')->all(),
            $periodStart,
            $periodEnd,
        );

        $revenue = $this->buildSection(
            $accounts,
            $activity,
            'Revenue',
            [AccountTypeEnum::REVENUE->value],
            creditNormal: true,
        );
        $cogs = $this->buildSection(
            $accounts,
            $activity,
            'Cost of Goods Sold',
            [AccountTypeEnum::COGS->value],
        );
        $grossProfit = $revenue->total - $cogs->total;

        $operatingExpenses = $this->buildSection(
            $accounts,
            $activity,
            'Operating Expenses',
            [AccountTypeEnum::EXPENSE->value],
        );
        $operatingIncome = $grossProfit - $operatingExpenses->total;

        $otherIncome = $this->buildSection(
            $accounts,
            $activity,
            'Other Income',
            [AccountTypeEnum::OTHER_INCOME->value],
            creditNormal: true,
        );
        $otherExpenses = $this->buildSection(
            $accounts,
            $activity,
            'Other Expenses',
            [AccountTypeEnum::OTHER_EXPENSE->value],
        );
        $netIncome = $operatingIncome + $otherIncome->total - $otherExpenses->total;

        return new ProfitAndLossData(
            period_start: $periodStart,
            period_end: $periodEnd,
            currency: $currency,
            revenue: $revenue,
            cogs: $cogs,
            gross_profit: $grossProfit,
            operating_expenses: $operatingExpenses,
            operating_income: $operatingIncome,
            other_income: $otherIncome,
            other_expenses: $otherExpenses,
            net_income: $netIncome,
        );
    }

    /**
     * Revenue and other income are credit-normal; costs and expenses are debit-normal.
     *
     * @param  Collection<int, Account>                                    $accounts
     * @param  array<int, array{debit: float, credit: float, net: float}>  $activity
     * @param  array<int, string>                                          $types
     */
    private function buildSection(
        Collection $accounts,
        array $activity,
        string $title,
        array $types,
        bool $creditNormal = false,
    ): ReportSection {
        $lines = [];
        $total = 0.0;

        foreach ($accounts as $account) {
            if (! in_array($account->account_type->value, $types, true)) {
                continue;
            }
            $row = $activity[$account->id] ?? null;
            if ($row === null) {
                continue;
            }
            $amount = $creditNormal ? $row['credit'] - $row['debit'] : $row['debit'] - $row['credit'];
            if ($amount === 0.0) {
                continue;
            }
            $lines[] = ReportLineItem::forAccount($account, $amount);
            $total += $amount;
        }

        return new ReportSection(
            title: $title,
            lines: new DataCollection(ReportLineItem::class, $lines),
            total: $total,
        );
    }
}
