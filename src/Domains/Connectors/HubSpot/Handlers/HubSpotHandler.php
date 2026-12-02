<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Handlers;

use Baka\Contracts\BaseIntegration;
use Kanvas\Connectors\HubSpot\Client;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Override;

class HubSpotHandler extends BaseIntegration
{
    #[Override]
    public function setup(): bool
    {
        $accessToken = trim((string) ($this->data['access_token'] ?? ''));
        $appSecret = trim((string) ($this->data['app_secret'] ?? ''));

        if ($accessToken === '' || $appSecret === '') {
            throw new ValidationException('HubSpot access_token and app_secret are required');
        }

        $this->company->set(ConfigurationEnum::ACCESS_TOKEN->value, $accessToken);
        $this->company->set(ConfigurationEnum::APP_SECRET->value, $appSecret);

        new Client($accessToken)->request('get', '/crm/v3/objects/contacts', ['limit' => 1]);

        return true;
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::ACCESS_TOKEN->value,
            ConfigurationEnum::APP_SECRET->value,
        ];
    }
}
