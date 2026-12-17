<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Workflow\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;

/**
 * A call is logged through the dealer's CarDashboard browser session, which most dealers never
 * stored: that is a skip. A lead missing its VinSolutions ids or a session that died is a FAILED run
 * for someone to fix, not a Sentry report.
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

        if (! $entity instanceof Lead || ! $entity->get('downloaded_from_vin_solution')) {
            return $this->skipWorkflow('Not a VinSolutions lead; no call to log');
        }

        if (empty($entity->company->get(ConfigurationEnum::SESSION_COOKIES->value))) {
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
