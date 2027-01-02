<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries\Campaigns;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignVariable;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Services\CampaignVariableService;

class CampaignVariablesQuery
{
    use ResolvesActingContext;

    /**
     * @return list<array<string, mixed>>
     */
    public function variables(mixed $rootValue, array $request): array
    {
        $recipientType = RecipientTypeEnum::tryFrom($request['recipient_type'])
            ?? throw new ValidationException('recipient_type must be lead, people or user.');
        $ctx = $this->actingContext();

        return array_map(
            static fn (CampaignVariable $variable): array => $variable->toArray(),
            new CampaignVariableService($ctx->app, $ctx->company)->for($recipientType)
        );
    }
}
