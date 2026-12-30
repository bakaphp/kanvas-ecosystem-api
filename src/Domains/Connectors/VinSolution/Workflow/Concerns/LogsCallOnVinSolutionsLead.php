<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

/**
 * A call is logged through the dealer's CarDashboard browser session, which most dealers never
 * stored: that is a skip, like a lead with no VinSolutions lead id. A lead missing its other ids or
 * a session that died is a FAILED run for someone to fix, not a Sentry report.
 *
 * @phpstan-require-extends KanvasActivity
 */
trait LogsCallOnVinSolutionsLead
{
    /**
     * @param Closure(Lead): array<string, mixed> $logCall logs the call and returns what the run reports
     */
    private function logCallOnVinSolutionsLead(
        Model $entity,
        Apps $app,
        array $params,
        Closure $logCall
    ): array {
        $this->overwriteAppService($app);

        if (! $entity instanceof Lead || empty($entity->get(CustomFieldEnum::LEADS->value))) {
            return $this->skipWorkflow('Not a VinSolutions lead; no call to log');
        }

        if (! SessionTokenService::isStored($entity->company)) {
            return $this->skipWorkflow('Company has no VinSolutions browser session to log the call with');
        }

        return $this->executeIntegration(
            entity: $entity,
            app: $app,
            integration: IntegrationsEnum::VIN_SOLUTION,
            additionalParams: $params,
            integrationOperation: function () use ($entity, $logCall): array {
                try {
                    return ['lead_id' => $entity->getId(), ...$logCall($entity)];
                } catch (ValidationException $e) {
                    return $this->failWorkflow([
                        'message' => $e->getMessage(),
                        'lead_id' => $entity->getId(),
                    ]);
                }
            },
            company: $entity->company,
        );
    }
}
