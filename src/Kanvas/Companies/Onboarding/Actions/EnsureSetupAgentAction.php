<?php

declare(strict_types=1);

namespace Kanvas\Companies\Onboarding\Actions;

use Kanvas\Companies\Onboarding\Models\CompanyOnboarding;
use Kanvas\Companies\Onboarding\Services\OnboardingAgentTemplateService;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;

/**
 * Ginny comes with every onboarding, whichever way it ends: provisioned, completed (a blank workspace
 * included) or skipped. She is built exactly as the provisioning run builds her and recorded under
 * her item, so the screens show her state the same way on every path.
 */
final class EnsureSetupAgentAction
{
    public function __construct(
        private readonly CompanyOnboarding $row,
        private readonly Users $user,
    ) {
    }

    /**
     * @return Agent|null null when she could not be made; the reason is on the row under her item
     */
    public function execute(): ?Agent
    {
        return $this->agent($this->provision());
    }

    public function executeOrFail(): Agent
    {
        $result = $this->provision();

        return $this->agent($result) ?? throw new ValidationException(
            (string) ($result['error'] ?? 'The setup agent could not be provisioned'),
        );
    }

    /**
     * @return array{status: string, agent_id: ?int, error: ?string}
     */
    private function provision(): array
    {
        $app = $this->row->app;
        $company = $this->row->company;
        $item = new OnboardingAgentTemplateService()->setupAgentItem($app);

        $result = new ProvisionOnboardingItemAction(
            $app,
            $company,
            $company->user ?? $this->user,
            $item,
        )->execute();

        $this->row->dataSet('provisioning.' . $item['slug'], $result);

        return $result;
    }

    /**
     * @param array{status: string, agent_id: ?int, error: ?string} $result
     */
    private function agent(array $result): ?Agent
    {
        return ! empty($result['agent_id']) ? Agent::query()->whereKey((int) $result['agent_id'])->first() : null;
    }
}
