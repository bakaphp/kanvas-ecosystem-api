<?php

declare(strict_types=1);

namespace Kanvas\Connectors\ReadAi\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Support\Str;
use Kanvas\Connectors\ReadAi\Enums\ConfigurationEnum;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Orchestrator\Routing\Concerns\SwitchesMeetingRouting;
use Override;

/**
 * Read.ai has no API for creating a webhook: a workspace admin creates it in Read.ai, points it at the
 * company's orchestrator receiver and copies its signing key here. The key is all this stores; the
 * orchestrator's Read.ai adapter checks every request against it.
 */
class ReadAiHandler extends BaseIntegration
{
    use SwitchesMeetingRouting;

    #[Override]
    public function setup(): bool
    {
        $signingKey = Str::trimToNull((string) ($this->data['signing_key'] ?? ''));

        if ($signingKey === null) {
            throw new ValidationException('The Read.ai webhook signing key is required.');
        }

        if (base64_decode($signingKey, true) === false) {
            throw new ValidationException('That is not a Read.ai signing key — copy it again from the webhook settings.');
        }

        $this->company->setEncrypted(ConfigurationEnum::SIGNING_KEY->value, $signingKey);

        return true;
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return [
            ConfigurationEnum::SIGNING_KEY->value,
        ];
    }
}
