<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Mutations\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use App\GraphQL\HumanResources\Queries\Meeting\MeetingWebhookQuery;
use Baka\Http\Exceptions\SsrfException;
use Baka\Http\SafeUrl;
use Baka\Support\Str;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Deliveries\Enums\MeetingSettingEnum;

class MeetingWebhookMutation
{
    use ResolvesActingContext;

    /**
     * @return array{url: ?string, has_secret: bool}
     */
    public function setCompleted(mixed $rootValue, array $request): array
    {
        $company = $this->actingContext()->company;
        $url = Str::trimToNull($request['url'] ?? null);
        $secret = Str::trimToNull($request['secret'] ?? null);

        if ($url === null) {
            $company->del(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value);
            $company->del(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value);

            return MeetingWebhookQuery::describe($company);
        }

        try {
            // Checked again on every send: the name can point somewhere else by then.
            SafeUrl::assertSafe($url);
        } catch (SsrfException) {
            throw new ValidationException('The webhook address must be a public https or http address');
        }

        if ($secret === null && ! $company->isSecret(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value)) {
            throw new ValidationException('The webhook needs a secret to sign its calls with');
        }

        $company->set(MeetingSettingEnum::COMPLETED_WEBHOOK_URL->value, $url);

        if ($secret !== null) {
            $company->setEncrypted(MeetingSettingEnum::COMPLETED_WEBHOOK_SECRET->value, $secret);
        }

        return MeetingWebhookQuery::describe($company);
    }
}
