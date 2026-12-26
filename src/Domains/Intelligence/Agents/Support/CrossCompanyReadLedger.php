<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Support;

use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Ledger\Actions\AppendEventAction;
use Kanvas\NervousSystem\Ledger\DataTransferObject\Event as EventData;
use Kanvas\NervousSystem\Ledger\Enums\EventStatusEnum;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * One event per turn and reach (the scope's ids), stamped with the tool that first crossed, and one per
 * call for a whole-app read. A failed write never fails a scoped read; a whole-app read asks first.
 */
final class CrossCompanyReadLedger
{
    public const string EVENT_TYPE = 'agent.cross_company_read';

    public static function record(CompanyScope $scope, string $tool): void
    {
        if (! $scope->shouldAudit() || ! $scope->markAudited(implode(',', $scope->companyIds))) {
            return;
        }

        self::append(
            $scope->app,
            $scope->ownCompany,
            $scope->agentId,
            $scope->requestingUser,
            ['first_tool' => $tool, 'companies' => $scope->companyIds, 'narrowed' => $scope->narrowed],
        );
    }

    /**
     * The search text stays out of the payload: it is somebody's name, email or phone.
     *
     * @return bool false when nothing was recorded, and the caller must not read
     */
    public static function recordWholeApp(Agent $agent, Users $requester, string $tool): bool
    {
        return self::append(
            $agent->app,
            $agent->company,
            $agent->getId(),
            $requester,
            ['first_tool' => $tool, 'whole_app' => true],
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function append(
        Apps $app,
        Companies $company,
        ?int $agentId,
        ?Users $requester,
        array $payload,
    ): bool {
        try {
            new AppendEventAction(
                new EventData(
                    app: $app,
                    company: $company,
                    sourceDomain: 'Intelligence',
                    eventType: self::EVENT_TYPE,
                    status: EventStatusEnum::INFO,
                    sourceEntityType: $agentId !== null ? Agent::class : null,
                    sourceEntityId: $agentId,
                    actorType: $requester !== null ? 'User' : 'System',
                    actorId: $requester?->getId(),
                    payload: $payload,
                    occurredAt: Carbon::now(),
                ),
            )->execute();
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }
}
