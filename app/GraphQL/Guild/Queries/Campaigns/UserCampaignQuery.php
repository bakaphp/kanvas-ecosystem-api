<?php

declare(strict_types=1);

namespace App\GraphQL\Guild\Queries\Campaigns;

use App\GraphQL\Concerns\ReadsUserCampaignInput;
use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Campaigns\Actions\RenderUserCampaignAction;
use Kanvas\Guild\Campaigns\DataTransferObject\AudienceCriteria;
use Kanvas\Guild\Campaigns\DataTransferObject\UserCampaign as UserCampaignData;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Services\UserCampaignAudienceService;
use Kanvas\Guild\Campaigns\Support\UserCampaignGate;
use Kanvas\Guild\Campaigns\Support\UserCampaignSettings;

class UserCampaignQuery
{
    use ReadsUserCampaignInput;
    use ResolvesActingContext;

    /**
     * @return array<string, mixed>
     */
    public function audience(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();
        new UserCampaignGate($ctx->app)->assertMayMailAppUsers($ctx->company);

        $preview = new UserCampaignAudienceService(
            $ctx->app,
            $ctx->company,
            AudienceCriteria::forFilters($this->userCampaignFilters($request['filters'] ?? []))
        )->preview();

        return [
            'eligible_count' => $preview->eligible,
            'samples' => $preview->samples,
            'excluded_count' => $preview->excludedCount(),
            'excluded' => array_map(
                static fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count],
                array_keys($preview->exclusions),
                $preview->exclusions
            ),
            'size_cap' => new UserCampaignSettings($ctx->app)->sizeCap(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(mixed $rootValue, array $request): array
    {
        $ctx = $this->actingContext();
        new UserCampaignGate($ctx->app)->assertMayMailAppUsers($ctx->company);

        $data = UserCampaignData::from(
            $ctx->app,
            $ctx->user,
            $ctx->company,
            $this->userCampaignInput($request['input'])
        );

        return [
            'subject' => $data->subject,
            ...new RenderUserCampaignAction($data->toCampaign(), $ctx->user)->execute(),
        ];
    }

    public function previewHtml(Campaign $campaign): ?string
    {
        if ($campaign->recipient_type !== RecipientTypeEnum::USER) {
            return null;
        }

        try {
            return new RenderUserCampaignAction($campaign, auth()->user())->execute()['html'];
        } catch (ModelNotFoundException) {
            return null;
        }
    }
}
