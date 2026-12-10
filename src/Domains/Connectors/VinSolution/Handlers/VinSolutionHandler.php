<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Contracts\DefaultRule;
use Kanvas\Connectors\SalesAssist\Concerns\DeclaresSalesAssistPullRules;
use Kanvas\Connectors\VinSolution\Client;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Workflow\PushLinkedFieldsVehiclesActivity;
use Kanvas\Connectors\VinSolution\Workflow\StopResponseClockActivity;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Override;

class VinSolutionHandler extends BaseIntegration
{
    use DeclaresSalesAssistPullRules {
        defaultRules as salesAssistPullRules;
    }

    #[Override]
    public function defaultRules(): array
    {
        return [
            ...$this->salesAssistPullRules(),
            new DefaultRule(
                trigger: WorkflowEnum::AGENT_REACHED_OUT,
                model: Lead::class,
                activity: StopResponseClockActivity::class,
                name: 'VinSolution stop the response clock',
                isAsync: true,
            ),
            new DefaultRule(
                trigger: WorkflowEnum::CREATE_CUSTOM_FIELD,
                model: Lead::class,
                activity: PushLinkedFieldsVehiclesActivity::class,
                name: 'VinSolution push the PDF editor vehicles',
                isAsync: true,
                conditions: [self::pdfEditorSaved()],
            ),
        ];
    }

    #[Override]
    public function setup(): bool
    {
        $this->app->set(ConfigurationEnum::CLIENT_ID->value, $this->data['client_id']);
        $this->app->set(ConfigurationEnum::CLIENT_SECRET->value, $this->data['client_secret']);
        $this->app->set(ConfigurationEnum::API_KEY->value, $this->data['api_key']);
        $this->app->set(ConfigurationEnum::API_KEY_DIGITAL_SHOWROOM->value, $this->data['api_key_digital_showroom']);
        //  $this->app->set(ConfigurationEnum::COMPANY->value, $this->data['company_id']);
        //   $this->app->set(ConfigurationEnum::USER->value, $this->data['user_id']);
        $this->company->set(ConfigurationEnum::COMPANY->value, $this->data['dealer_id']);
        $this->company->user->set(ConfigurationEnum::getUserKey($this->company, $this->company->user), $this->data['user_id']);

        $client = new Client(
            (int) $this->data['dealer_id'],
            (int) $this->data['user_id'],
            $this->app
        );

        $response = $client->auth();

        return ! empty($response['access_token']);
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::COMPANY->value,
            ConfigurationEnum::SESSION_COOKIES->value,
        ];
    }

    #[Override]
    public function teardown(): void
    {
        parent::teardown();

        $this->company->user->del(ConfigurationEnum::getUserKey($this->company, $this->company->user));
    }
}
