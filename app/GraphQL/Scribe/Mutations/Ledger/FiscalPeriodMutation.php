<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\Ledger;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Support\Carbon;
use Kanvas\Scribe\Ledger\Actions\CloseFiscalPeriodAction;
use Kanvas\Scribe\Ledger\Actions\OpenFiscalPeriodAction;
use Kanvas\Scribe\Ledger\Actions\ReopenFiscalPeriodAction;
use Kanvas\Scribe\Ledger\Enums\FiscalPeriodStatusEnum;
use Kanvas\Scribe\Ledger\Models\FiscalPeriod;
use RuntimeException;

class FiscalPeriodMutation
{
    use ResolvesActingContext;

    public function open(mixed $rootValue, array $request): FiscalPeriod
    {
        $ctx = $this->actingContext();
        $input = $request['input'];

        return new OpenFiscalPeriodAction(
            app: $ctx->app,
            company: $ctx->company,
            periodStart: Carbon::parse((string) $input['period_start']),
            periodEnd: Carbon::parse((string) $input['period_end']),
            user: $ctx->user,
            metadata: $input['metadata'] ?? null,
        )->execute();
    }

    public function close(mixed $rootValue, array $request): FiscalPeriod
    {
        $ctx = $this->actingContext();

        $period = $this->findPeriod((int) $request['id'], $ctx->app, $ctx->company);

        $hard = (bool) ($request['hard'] ?? false);

        return new CloseFiscalPeriodAction(
            period: $period,
            targetStatus: $hard ? FiscalPeriodStatusEnum::HARD_CLOSED : FiscalPeriodStatusEnum::SOFT_CLOSED,
            user: $ctx->user,
            closeNotes: $request['close_notes'] ?? null,
        )->execute();
    }

    public function reopen(mixed $rootValue, array $request): FiscalPeriod
    {
        $ctx = $this->actingContext();

        $period = $this->findPeriod((int) $request['id'], $ctx->app, $ctx->company);

        return new ReopenFiscalPeriodAction(
            period: $period,
            user: $ctx->user,
            reopenNotes: $request['reopen_notes'] ?? null,
        )->execute();
    }

    private function findPeriod(int $id, AppInterface $app, CompanyInterface $company): FiscalPeriod
    {
        $period = FiscalPeriod::query()
            ->where('id', $id)
            ->where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->first();

        if ($period === null) {
            throw new RuntimeException(
                "Fiscal period {$id} not found in app {$app->getId()} / company {$company->getId()}."
            );
        }

        return $period;
    }
}
