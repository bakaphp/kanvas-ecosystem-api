<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Queries\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;

class MeetingWebhookQuery
{
    use ResolvesActingContext;

    /**
     * @return array{url: ?string, has_secret: bool}
     */
    public function completed(mixed $rootValue, array $request): array
    {
        return self::describe($this->actingContext()->company);
    }

    /**
     * @return array{url: ?string, has_secret: bool}
     */
    public static function describe(CompanyInterface $company): array
    {
        return [
            'url' => Str::trimToNull((string) $company->get(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value)),
            'has_secret' => $company->isSecret(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value),
        ];
    }
}
