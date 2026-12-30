<?php

declare(strict_types=1);

namespace App\GraphQL\Event\Mutations\Schedule;

use App\GraphQL\Event\Traits\ResolvesScheduleResource;
use Kanvas\Apps\Models\Apps;
use Kanvas\Event\Events\Actions\BuildScheduleResponseAction;
use Kanvas\Event\Events\Actions\CreateScheduleHistoryAction;
use Kanvas\Event\Events\Actions\SetResourceScheduleAction;
use Kanvas\Event\Events\Enums\ScheduleTypeEnum;

class ResourceScheduleMutation
{
    use ResolvesScheduleResource;

    public function set(mixed $root, array $req): array
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        $input = $req['input'];
        $resource = $this->getResource($input['resources_type'], $input['resources_id'], $company);

        $days = collect($input['days'])->keyBy('day')->map(fn (array $d) => [
            'active' => $d['active'],
            'open' => $d['open'] ?? null,
            'close' => $d['close'] ?? null,
            'periods' => $d['periods'] ?? null,
        ])->all();

        $scheduleType = ScheduleTypeEnum::from(strtolower($input['schedule_type']));

        $startAt = ($input['start_at'] ?? null)?->clone()->startOfDay();
        $endAt = ($input['end_at'] ?? null)?->clone()->endOfDay();

        $rules = new SetResourceScheduleAction(
            resource: $resource,
            app: $app,
            company: $company,
            days: $days,
            scheduleType: $scheduleType,
            slotDurationMin: $input['slot_duration_min'] ?? 60,
            capacityOverride: $input['capacity_override'] ?? null,
            generateSlots: $input['generate_slots'] ?? true,
            startAt: $startAt,
            endAt: $endAt,
        )->execute();

        new CreateScheduleHistoryAction(
            app: $app,
            company: $company,
            user: $user,
            resource: $resource,
            action: 'set_resource_schedule',
            payload: [
                'schedule_type' => $input['schedule_type'],
                'days' => $input['days'],
                'slot_duration_min' => $input['slot_duration_min'] ?? 60,
                'capacity_override' => $input['capacity_override'] ?? null,
            ],
        )->execute();

        return new BuildScheduleResponseAction($resource, $app, $rules)->execute();
    }
}
