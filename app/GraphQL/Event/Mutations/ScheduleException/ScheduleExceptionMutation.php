<?php

declare(strict_types=1);

namespace App\GraphQL\Event\Mutations\ScheduleException;

use App\GraphQL\Event\Traits\ResolvesScheduleResource;
use Kanvas\Apps\Models\Apps;
use Kanvas\Event\Events\Actions\CreateScheduleHistoryAction;
use Kanvas\Event\Events\Models\ScheduleException;
use Kanvas\Exceptions\ValidationException;

class ScheduleExceptionMutation
{
    use ResolvesScheduleResource;

    public function create(mixed $root, array $req): ScheduleException
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        $input = $req['input'];
        $entity = $this->getResource($input['resources_type'], $input['resources_id'], $company);

        $overlap = ScheduleException::where('resources_id', $entity->getId())
            ->where('resources_type', $entity->getMorphClass())
            ->where('apps_id', $app->getId())
            ->where('companies_id', $company->getId())
            ->where('is_deleted', false)
            ->where(function ($query) use ($input) {
                $query->where('window_start', '<', $input['window_end'])
                      ->where('window_end', '>', $input['window_start']);
            })
            ->exists();

        if ($overlap) {
            throw new ValidationException('Exception overlaps with an existing exception for this resource');
        }

        $exception = ScheduleException::create([
            'apps_id' => $app->getId(),
            'companies_id' => $company->getId(),
            'resources_id' => $entity->getId(),
            'resources_type' => $entity->getMorphClass(),
            'window_start' => $input['window_start'],
            'window_end' => $input['window_end'],
            'kind' => strtolower($input['kind']),
            'reason' => $input['reason'] ?? null,
        ]);

        new CreateScheduleHistoryAction(
            app: $app,
            company: $company,
            user: $user,
            resource: $entity,
            action: 'create_exception',
            payload: [
                'exception_id' => $exception->getId(),
                'window_start' => $input['window_start'],
                'window_end' => $input['window_end'],
                'kind' => strtolower($input['kind']),
                'reason' => $input['reason'] ?? null,
            ],
        )->execute();

        return $exception;
    }

    public function delete(mixed $root, array $req): bool
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        $exception = ScheduleException::getByIdFromCompanyApp((int) $req['id'], $company, $app);

        new CreateScheduleHistoryAction(
            app: $app,
            company: $company,
            user: $user,
            resource: $exception->resource,
            action: 'delete_exception',
            payload: [
                'exception_id' => $exception->getId(),
                'window_start' => (string) $exception->window_start,
                'window_end' => (string) $exception->window_end,
                'kind' => $exception->kind,
                'reason' => $exception->reason,
            ],
        )->execute();

        return $exception->delete();
    }
}
