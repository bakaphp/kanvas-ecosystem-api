<?php

declare(strict_types=1);

namespace App\GraphQL\Scribe\Mutations\BillingSchedules;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Scribe\BillingSchedules\Actions\CreateBillingScheduleAction;
use Kanvas\Scribe\BillingSchedules\Actions\CreateBillingScheduleFromInvoiceAction;
use Kanvas\Scribe\BillingSchedules\Actions\DeleteBillingScheduleAction;
use Kanvas\Scribe\BillingSchedules\Actions\UpdateBillingScheduleAction;
use Kanvas\Scribe\BillingSchedules\DataTransferObject\BillingSchedule as BillingScheduleData;
use Kanvas\Scribe\BillingSchedules\Enums\BillingScheduleStatusEnum;
use Kanvas\Scribe\BillingSchedules\Models\BillingSchedule;
use Kanvas\Scribe\Invoices\Models\Invoice;

class BillingScheduleMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): BillingSchedule
    {
        $ctx = $this->actingContext();

        return new CreateBillingScheduleAction(
            data: BillingScheduleData::from($ctx->app, $ctx->company, $request['input']),
            user: $ctx->user,
        )->execute();
    }

    public function fromInvoice(mixed $rootValue, array $request): BillingSchedule
    {
        $ctx = $this->actingContext();

        return new CreateBillingScheduleFromInvoiceAction(
            invoice: Invoice::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app),
            input: $request['input'],
            user: $ctx->user,
        )->execute();
    }

    public function update(mixed $rootValue, array $request): BillingSchedule
    {
        $ctx = $this->actingContext();
        $schedule = BillingSchedule::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);

        return new UpdateBillingScheduleAction(
            schedule: $schedule,
            data: BillingScheduleData::forUpdate($schedule, $request['input']),
        )->execute();
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        $ctx = $this->actingContext();

        return new DeleteBillingScheduleAction(
            BillingSchedule::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app),
        )->execute();
    }

    public function pause(mixed $rootValue, array $request): BillingSchedule
    {
        return $this->update($rootValue, [
            'id' => $request['id'],
            'input' => ['status' => BillingScheduleStatusEnum::PAUSED->value],
        ]);
    }

    public function resume(mixed $rootValue, array $request): BillingSchedule
    {
        return $this->update($rootValue, [
            'id' => $request['id'],
            'input' => ['status' => BillingScheduleStatusEnum::ACTIVE->value],
        ]);
    }
}
