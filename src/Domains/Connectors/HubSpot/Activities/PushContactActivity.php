<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Activities;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Connectors\HubSpot\Actions\PushContactAction;
use Kanvas\Connectors\HubSpot\Activities\Concerns\RunsHubSpotOperation;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\KanvasActivity;
use Override;

#[WorkflowAction(
    name: 'HubSpot Push Contact',
    description: 'Creates or updates the HubSpot contact of a person (name, email, phones, address), matching an '
        . 'existing HubSpot contact by email. Sends only what changed. Created on the company when HubSpot is connected.',
    integration: IntegrationsEnum::HUBSPOT,
)]
final class PushContactActivity extends KanvasActivity implements WorkflowActivityInterface
{
    use RunsHubSpotOperation;

    #[Override]
    public function execute(Model $people, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $people,
            app: $app,
            integration: IntegrationsEnum::HUBSPOT,
            additionalParams: $params,
            integrationOperation: fn (
                People $people,
                AppInterface $app,
                IntegrationsCompany $integrationCompany
            ): array => $this->runHubSpot(fn (): array => [
                'contact_id' => new PushContactAction($people, HubSpotClient::for($integrationCompany))->execute(),
            ]),
            company: $people->company,
        );
    }
}
