<?php

declare(strict_types=1);

namespace Kanvas\Workflow\Integrations\Imports\Actions;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Workflow\Integrations\Imports\Models\IntegrationImport;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;

/**
 * Takes the start lock so a cancel sent while a start is still in prepare() waits for that run to
 * exist and cancels it, instead of answering that nothing is running. Not gated on the integration
 * being active: a disconnected integration's stuck run must still be cancellable.
 */
class CancelIntegrationImportAction
{
    public function __construct(
        protected IntegrationsCompany $integrationCompany,
        protected string $entity,
    ) {
    }

    public function execute(): IntegrationImport
    {
        $lock = IntegrationImport::lockFor($this->integrationCompany, $this->entity);

        try {
            return $lock->block(5, function (): IntegrationImport {
                $run = IntegrationImport::latestFor($this->integrationCompany, $this->entity);

                if ($run === null || ! $run->status->isInProgress()) {
                    throw new ValidationException(sprintf('There is no %s import in progress.', $this->entity));
                }

                $run->cancel();

                return $run;
            });
        } catch (LockTimeoutException) {
            throw new ValidationException(
                sprintf('The %s import is still starting. Try again in a moment.', $this->entity)
            );
        }
    }
}
