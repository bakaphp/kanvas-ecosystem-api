<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BoostedCrm\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Support\Str;
use Kanvas\Connectors\BoostedCrm\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Override;

class BoostedCrmHandler extends BaseIntegration
{
    #[Override]
    public function setup(): bool
    {
        $apiKey = Str::trimToNull((string) ($this->data['api_key'] ?? ''));

        if ($apiKey === null) {
            throw new ValidationException('Boosted CRM api_key is required');
        }

        $this->company->set(ConfigurationEnum::API_KEY->value, $apiKey);

        return true;
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::API_KEY->value,
        ];
    }
}
