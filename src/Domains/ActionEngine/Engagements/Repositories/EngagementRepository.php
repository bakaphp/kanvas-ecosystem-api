<?php

declare(strict_types=1);

namespace Kanvas\ActionEngine\Engagements\Repositories;

use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\ActionEngine\Actions\Models\Action;
use Kanvas\ActionEngine\Actions\Models\CompanyAction;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;

class EngagementRepository
{
    public static function findEngagementForLead(
        Lead $lead,
        string $actionSlug,
        string $stage,
        string $order = 'DESC'
    ): ?Engagement {
        return self::findEngagementForLeadBuilder(
            $lead,
            $actionSlug,
            $stage,
            $order
        )->first();
    }

    public static function findEngagementForLeadAndEntity(
        Lead $lead,
        string $actionSlug,
        string $stage,
        string $entityUuid,
        string $order = 'DESC'
    ): ?Engagement {
        return self::findEngagementForLeadBuilder(
            $lead,
            $actionSlug,
            $stage,
            $order
        )->where(
            'entity_uuid',
            $entityUuid
        )->first();
    }

    /**
     * Per-person engagements (main buyer + co-buyers): `findEngagementForLead` would return whichever
     * person's row is newest.
     */
    public static function findEngagementForLeadPeople(
        Lead $lead,
        People $people,
        string $actionSlug,
        string $stage,
        string $order = 'DESC'
    ): ?Engagement {
        return self::findEngagementForLeadBuilder(
            $lead,
            $actionSlug,
            $stage,
            $order
        )->where(
            'people_id',
            $people->getId()
        )->first();
    }

    public static function findLatestForLeadEntity(Lead $lead, string $entityUuid): ?Engagement
    {
        return Engagement::query()
            ->where('leads_id', $lead->getId())
            ->where('entity_uuid', $entityUuid)
            ->fromApp($lead->app)
            ->fromCompany($lead->company)
            ->notDeleted()
            ->orderByDesc('id')
            ->first();
    }

    public static function findEngagementForLeadBuilder(
        Lead $lead,
        string $actionSlug,
        string $stage,
        string $order = 'DESC'
    ): Builder {
        $action = Action::getBySlug($actionSlug, $lead->company)
            ?? throw new ModelNotFoundException("Action '{$actionSlug}' not found");

        $companyAction = CompanyAction::getByAction(
            $action,
            $lead->company,
            $lead->app
        );

        if (! $companyAction->pipeline()->exists()) {
            throw new ModelNotFoundException("Pipeline not found for action '{$actionSlug}'");
        }

        $engagementStage = $companyAction->pipeline
                ->stages()
                ->where('slug', $stage)
                ->firstOrFail();

        return self::leadStageQuery($lead, $engagementStage->getId(), $order);
    }

    /**
     * Unlike findEngagementForLeadBuilder, it keeps to the one company action (another action can share
     * its pipeline) and answers null instead of throwing when the action has no pipeline or no such stage.
     */
    public static function findLeadEngagementForCompanyAction(
        Lead $lead,
        CompanyAction $companyAction,
        string $stage,
        string $order = 'DESC'
    ): ?Engagement {
        $stageId = $companyAction->pipeline?->stages()->where('slug', $stage)->value('id');

        if ($stageId === null) {
            return null;
        }

        return self::leadStageQuery($lead, (int) $stageId, $order)
            ->where('companies_actions_id', $companyAction->getId())
            ->first();
    }

    private static function leadStageQuery(Lead $lead, int $stageId, string $order): Builder
    {
        return Engagement::query()->where('leads_id', $lead->getId())
            ->where('pipelines_stages_id', $stageId)
            ->fromApp($lead->app)
            ->fromCompany($lead->company)
            ->notDeleted()
            ->orderBy('id', $order);
    }
}
